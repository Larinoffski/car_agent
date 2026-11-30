# Domain events: from a confirmed lead to the dealer

A lead reaches the dealer exactly once in effect although every hop between the confirmation and the mail is at-least-once. Decisions: ADR 0068 (outbox and relay), ADR 0069 (topology and consumer); the swap point of the bus is ADR 0022.

## What is mocked

Nothing is sent to a real dealer. The notification is a mail through Laravel's mailer, and `MAIL_MAILER` defaults to `log`: the mail, with the contact details in its body, is written to the log, because the dealers of the MVP are synthetic and have no inbox. The log of a stack that runs the consumer therefore holds contact details; it is a development convenience, not a place for them in production. `EVENT_BUS_DRIVER` defaults to `log` too, under which the relay writes the event to the log and marks it published and there is no consumer. The broker is real only under `EVENT_BUS_DRIVER=rabbitmq` with the `rabbitmq` compose profile.

## The flow

```
POST .../confirm
  │ one transaction
  ▼
leads row + outbox_events row (lead.created)   pending_action confirmed
  │ commit
  ▼
outbox:relay ── FOR UPDATE SKIP LOCKED, one transaction per event ──▶ EventBus::publish
  │ marks published_at after the broker confirmed                      (exchange domain_events,
  ▼                                                                      key lead.created)
leads.notify_dealer (work queue) ◀──────────────────────────────────────┘
  │ leads:notify-dealer: one message at a time, manual ack
  ▼
transaction: lock lead, check processed_events, send mail, lead = sent, record event id
  │ commit, then ack
  ▼
dealer's mail (the log)
```

| Hop | Guarantee | What can go wrong and what follows |
|---|---|---|
| confirm to outbox | Atomic: the lead, the action and the event commit together or not at all. The event holds `lead_id`, `listing_id`, `dealer_id` only. | A rollback removes all three. There is never a lead without its event, nor an event without its lead. |
| outbox to broker | At-least-once. An event is published only after a commit, marked only after the broker confirmed it (mandatory, publisher confirms). | The broker is down or does not confirm: the error is recorded (`last_error`, sanitised and bounded), `attempts` grows and `next_attempt_at` moves by 5, 10, 20 ... seconds up to 300; the run stops at its first failure. The process dies between the publish and the mark: the row is unpublished, the next run publishes the same `event_id` again (a duplicate on the queue). Several relays are safe: they take different rows. |
| broker to consumer | At-least-once, with manual acks after the commit and a prefetch of 5. | The consumer dies before the ack: the broker redelivers. |
| consumer to dealer | Once in effect: the event id is recorded in the transaction that marks the lead `sent`, and the lead row is locked, so duplicates and concurrent deliveries do nothing. | The mail fails: the transaction rolls back, the message is rejected and returns after 30 seconds, up to 5 deliveries, then it goes to the dead-letter queue. The process dies after the mail left and before the commit: the redelivery sends a second mail (send-then-mark: a duplicate, never a loss; the subject names the request). |

Ordering: per event only. A failed event waits for its backoff while later ones are published, several relays run side by side, and a retry returns a message behind newer ones. The consumer needs no order: it reads the current state of the lead.

## Topology

Declared by `make topology` (`events:declare-topology`), idempotent. The names derive from `RABBITMQ_CONSUMER_QUEUE` (default `leads.notify_dealer`).

| Object | Name | Arguments |
|---|---|---|
| exchange (topic, durable) | `domain_events` | |
| work queue (durable) | `leads.notify_dealer`, bound with `lead.created` | dead-letters to `leads.notify_dealer.retry` |
| retry queue | `leads.notify_dealer.retry` | `x-message-ttl` = `RABBITMQ_CONSUMER_RETRY_DELAY_SECONDS` (30 s), dead-letters back to the work queue |
| dead-letter queue | `leads.notify_dealer.dlq` | none; filled by the consumer, emptied by `make replay-dlq` |

The dead-lettering goes through the default exchange, which routes by queue name. The delivery number of a message is read from the `x-death` header the broker maintains. Changing the retry delay of an existing deployment needs `leads.notify_dealer.retry` to be deleted before the next declaration.

## Failures

| Failure | Result |
|---|---|
| Body is not JSON, has no UUID `event_id`, no name or no payload object | Poison: copied to the dead-letter queue, acked, on the first delivery. |
| Event name other than `lead.created`, `lead_id` missing or not an integer, no such lead | Poison, the same. |
| Mail transport fails, a database error, any other exception | Rejected, retried after the delay, dead-lettered after `RABBITMQ_CONSUMER_MAX_DELIVERIES` (5) deliveries. |
| The copy to the dead-letter queue is not confirmed | The message is not acked; the exception ends the consumer; the broker redelivers when the channel closes. |
| The same event twice, or a second event of a lead already `sent` | Acked, no mail, no status change. |
| Two consumers, the same event, at once | The second waits for the lock of the lead, then finds the record: one mail. |
| `EVENT_BUS_DRIVER=log` | `leads:notify-dealer`, `events:declare-topology` and `events:replay-dlq` print that there is nothing to do and exit with a non-zero code. |

The replay of the dead-letter queue is in [runbooks/replay-dlq.md](runbooks/replay-dlq.md).

## Running it

| Command | Purpose |
|---|---|
| `make relay ARGS="--once"` | publish what is due and exit; without `--once` it runs until SIGTERM or Ctrl-C and sleeps `OUTBOX_POLL_SECONDS` (2) when idle. `--batch=` caps one run (`OUTBOX_BATCH`, 100). |
| `make topology` | declare the topology |
| `make consume` | `leads:notify-dealer`; `ARGS="--once"` or `ARGS="--max-messages=10"` for a bounded run; it stops on SIGTERM after the message in hand |
| `make replay-dlq ARGS="--limit=10"` | move dead-lettered messages back |

The scheduler (`routes/console.php`) runs `outbox:relay --once` every minute, so a stack that has no long-running worker, only `schedule:run`, still delivers events with up to a minute of delay; with the log driver that is all that is needed. Where latency matters, run `php artisan outbox:relay` as a service next to the app. The consumer is always a long-running process: a service with `php artisan leads:notify-dealer` and a restart policy. Neither is a compose service of this repository yet; the local stack runs them by hand (below).

Under the compose stack the driver variables cannot be put into the committed env files by an agent and do not belong in the secrets file; the broker is reached by the host `rabbitmq` and the mocked user and password of `envs/mock.env`:

```sh
make up COMPOSE_PROFILES=rabbitmq
docker exec -e EVENT_BUS_DRIVER=rabbitmq car_agent-app-1 php artisan events:declare-topology
docker exec -e EVENT_BUS_DRIVER=rabbitmq car_agent-app-1 php artisan outbox:relay --once
docker exec -e EVENT_BUS_DRIVER=rabbitmq car_agent-app-1 php artisan leads:notify-dealer --max-messages=1
```

Or set `EVENT_BUS_DRIVER=rabbitmq` in `envs/local.env` yourself and use the `make` targets.

## Data

| Table | Columns |
|---|---|
| `outbox_events` | `id`, `event_id` (UUID, unique), `name`, `payload` (`jsonb`), `occurred_at`, `published_at` (null until published), `attempts`, `last_error`, `next_attempt_at`; the partial index `outbox_events_due_idx` on `(next_attempt_at, id)` where `published_at IS NULL` |
| `processed_events` | `id`, `consumer`, `event_id` (UUID), `processed_at`; unique on `(consumer, event_id)` |

Both grow; nothing prunes them yet. To see events that are stuck: `SELECT id, name, attempts, last_error, next_attempt_at FROM outbox_events WHERE published_at IS NULL AND attempts > 0`.

## Tests

`make test` needs no broker: the broker side is tested against mocked channels (`tests/Unit/Events`), the relay and the consumer logic against the database (`tests/Feature/Events`), and the two properties that need real concurrency with two database connections or two processes in `tests/Feature/Concurrency` (`OutboxRelayLockTest`, `NotifyDealerLockTest`). The path through a real broker is run by hand, as described above and in the runbook.
