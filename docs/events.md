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
| outbox to broker | At-least-once. An event is published only after a commit, marked only after the broker confirmed it (mandatory, publisher confirms). | A failure is recorded (`last_error`: the class and SQLSTATE or code of an arbitrary throwable, the sanitised message only of `PoisonMessage` and `EventBusFailure`), `attempts` grows and `next_attempt_at` moves by 5, 10, 20 ... seconds up to 300. A failure of the event does not end the run: the next due event is tried. A failure of the bus itself (`EventBusUnavailable`: the broker is unreachable, closed the connection or channel, or did not confirm in time) ends the run, since every other event would fail the same way, and never parks an event. After `OUTBOX_MAX_ATTEMPTS` (10) failures of the event's own the row is parked (`failed_at`): the relay skips it and logs it once at error level until `outbox:retry-failed` re-arms it. The process dies between the publish and the mark: the row is unpublished, the next run publishes the same `event_id` again (a duplicate on the queue). Several relays are safe: they take different rows. |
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
| Mail transport fails, a database error, any other exception | Rejected, retried after the delay, dead-lettered after `RABBITMQ_CONSUMER_MAX_DELIVERIES` (5) deliveries. The `x-failure` header and the log carry the class (and SQLSTATE) of such an exception, never its message: it can hold bindings, an address or a subject. |
| The copy to the dead-letter queue is not confirmed | The message is not acked; the exception ends the consumer; the broker redelivers when the channel closes. |
| The same event twice, or a second event of a lead already `sent` | Acked, no mail, no status change. |
| Two consumers, the same event, at once | The second waits for the lock of the lead, then finds the record: one mail. |
| The lead was closed (`listings:mark-sold`, `leads:close-stale`) before the event was consumed | Acked, no mail; the event is recorded in `processed_events` and the log line `lead.created not delivered: the lead was closed before the event was consumed` (lead id and event id only) says why. If the consumer is down for longer than `stale_days`, `leads:close-stale` closes the leads whose events are still queued, and those dealer mails are silently skipped. |
| `EVENT_BUS_DRIVER=log` | `leads:notify-dealer`, `events:declare-topology` and `events:replay-dlq` print that there is nothing to do and exit with a non-zero code. |

The replay of the dead-letter queue is in [runbooks/replay-dlq.md](runbooks/replay-dlq.md).

## Running it

| Command | Purpose |
|---|---|
| `make relay ARGS="--once"` | publish what is due and exit; without `--once` it runs until SIGTERM or Ctrl-C and sleeps `OUTBOX_POLL_SECONDS` (2) when idle. `--batch=` caps one run (`OUTBOX_BATCH`, 100). |
| `make topology` | declare the topology |
| `make consume` | `leads:notify-dealer`; `ARGS="--once"` or `ARGS="--max-messages=10"` for a bounded run; it stops on SIGTERM after the message in hand |
| `make replay-dlq ARGS="--limit=10"` | move dead-lettered messages back; a failed republish stops the run, prints how many were moved and exits non-zero |
| `php artisan outbox:retry-failed {--id=}` | re-arm parked outbox events (all, or the one `outbox_events.id`) with a fresh attempt count |
| `php artisan events:prune {--days=}` | delete published outbox events and processed-event records older than `EVENTS_RETENTION_DAYS` (30); refuses outside local and testing without `--force`; the scheduler runs it daily |

The scheduler (`routes/console.php`) runs `outbox:relay --once` every minute, so a stack that has no long-running worker, only `schedule:run`, still delivers events with up to a minute of delay; with the log driver that is all that is needed. Where latency matters, run `php artisan outbox:relay` as a service next to the app. The consumer is always a long-running process: a service with `php artisan leads:notify-dealer` and a restart policy. Locally both are compose services of the local overlay, each in a profile that plain `make up` does not start: `scheduler` (`schedule:work`) and, in the `rabbitmq` profile, `consumer` (`leads:notify-dealer` with `EVENT_BUS_DRIVER=rabbitmq` and `restart: unless-stopped`). The relay alone is not a service: the scheduler runs it every minute. The commands below are the by-hand way.

The two services must agree on the driver. The `scheduler` service, which runs the relay, takes `EVENT_BUS_DRIVER` from the env file; the `consumer` service forces `EVENT_BUS_DRIVER=rabbitmq` whatever the env file says (a comment in `compose.local.yaml` next to the two services says the same). The full event path on the local stack needs `EVENT_BUS_DRIVER=rabbitmq` in the committed `envs/local.env` (the developer edits it) together with `COMPOSE_PROFILES=rabbitmq,scheduler`. With the default `log` driver the relay writes events to the log and never to the broker, so the running consumer has nothing to consume, and nothing reports the mismatch.

Under the compose stack the driver variables cannot be put into the committed env files by an agent and do not belong in the secrets file; the broker is reached by the host `rabbitmq` and the mocked user and password of `envs/mock.env`:

```sh
make up COMPOSE_PROFILES=rabbitmq
docker exec -e EVENT_BUS_DRIVER=rabbitmq car_agent-app-1 php artisan events:declare-topology
docker exec -e EVENT_BUS_DRIVER=rabbitmq car_agent-app-1 php artisan outbox:relay --once
docker exec -e EVENT_BUS_DRIVER=rabbitmq car_agent-app-1 php artisan leads:notify-dealer --max-messages=1
```

Or set `EVENT_BUS_DRIVER=rabbitmq` in `envs/local.env` yourself and use the `make` targets.

## Locking

Several paths take row locks on listings and leads. They take them in one global order (ADR 0071), kept in one class, `App\Modules\Leads\Locking\LeadLocks`:

1. the conversation row (`PendingActionService::confirm` only, `FOR UPDATE` on `conversations`);
2. the listing row;
3. lead rows, in ascending id, all in one `SELECT ... WHERE ... ORDER BY id FOR UPDATE` statement.

| Path | What it locks | Where it is in the order | On a lead that is locked right now |
|---|---|---|---|
| `PendingActionService::confirm` | the conversation (update), then the listing (`FOR SHARE`), then inserts a lead | 1, 2 | not applicable: it creates the lead |
| `NotifyDealer` | one lead (`FOR UPDATE`); it only reads the listing and the dealer, which never waits | 3, a single row | waits for it |
| `listings:mark-sold {id}` | the listing (`FOR UPDATE`), then the new leads of the listing | 2, 3 | waits, up to `LEADS_LOCK_TIMEOUT_MS`, then fails with nothing changed |
| `leads:close-stale {--days=}` | the new leads older than the cutoff, a batch (`LEADS_CLOSE_BATCH`, 500) per transaction | 3 | skips it (`SKIP LOCKED`); the next run finds it if it is still `new` |

Why it is enough: a cycle of waits needs two transactions that take two locks in opposite order. In this order every transaction that takes the listing takes it before any lead, and leads are taken in ascending id in a single statement, so one of two overlapping transactions queues behind the other. `NotifyDealer` holds one lead and waits for nothing else; `close-stale` never waits. `tests/Feature/Concurrency/LeadDeadlockTest.php` shows what happens without the order: two transactions that lock two leads in opposite order get `40P01 deadlock_detected` for one of them.

Who wins a lead that a mail and a closing both want: the one that locks the row first. If `NotifyDealer` is first, the closing meets a `sent` lead (the statement re-checks `status = 'new'` after the wait) and leaves it; if the closing is first, `NotifyDealer` finds `closed`, sends nothing, records the event and acks it. A lead is never both `sent` and `closed`. A `sent` lead on a sold listing is normal: the dealer was told before the listing was sold.

`listings:mark-sold` and `leads:close-stale` run in a transaction with `SET LOCAL lock_timeout` (`LEADS_LOCK_TIMEOUT_MS`, 3000, `config/leads.php`). A lock that is not granted in time ends the command with `LeadLocksBusy`, a message without SQL, and rolls the transaction back. The bound must exceed the mail transport timeout in every environment that really sends mail, because `NotifyDealer` holds its lead while it sends (see the limit above): the default of 3000 ms is right for `MAIL_MAILER=log` and not for a real SMTP transport, with which `listings:mark-sold` would fail as busy whenever a mail is slow. The coupling disappears once the mail leaves the lead transaction (ADR 0069, future work). `LeadLocks::transaction()` is top-level only: it throws a `LogicException` inside an open transaction, because `SET LOCAL` would outlive the call. `NotifyDealer` itself has no lock timeout.

A path that locks more than one of these rows must go through `LeadLocks` and keep the order. `tests/Feature/Concurrency`: `LeadLockOrderTest` (writers over the same leads at the same moment, 15 rounds; with the order replaced by a per-process arbitrary one it deadlocks in the fourth round), `NotifyDealerAndWritersTest` (both winners), `LeadLockTimeoutTest`, `ConfirmAndSoldListingTest`.

## Data

| Table | Columns |
|---|---|
| `outbox_events` | `id`, `event_id` (UUID, unique), `name`, `payload` (`jsonb`), `occurred_at`, `published_at` (null until published), `attempts`, `last_error`, `next_attempt_at`, `failed_at` (null unless parked); the partial index `outbox_events_due_idx` on `(next_attempt_at, id)` where `published_at IS NULL AND failed_at IS NULL` |
| `processed_events` | `id`, `consumer`, `event_id` (UUID), `processed_at`; unique on `(consumer, event_id)` |

`events:prune` (daily, by the scheduler) deletes published outbox rows and `processed_events` rows older than the retention. Unpublished and parked rows are never deleted. To see events that are stuck: `SELECT id, name, attempts, last_error, next_attempt_at, failed_at FROM outbox_events WHERE published_at IS NULL AND attempts > 0`.

**The retention must exceed the longest time a message can sit in the retry path or the dead-letter queue before a replay.** A message that comes back after its `processed_events` record was pruned is no longer recognised as processed and gets handled again; for a lead already `sent` the status check still prevents a second mail, but the guarantee then rests on that check alone. The retry path takes at most `RABBITMQ_CONSUMER_MAX_DELIVERIES` times the retry delay (minutes); the dead-letter queue has no bound, so a replay later than `EVENTS_RETENTION_DAYS` after the original handling falls outside it.

## Limits

- **The relay holds a row lock and an open transaction across the publish.** The bound is not the confirm timeout alone but the sum of the connect timeout (`RABBITMQ_CONNECT_TIMEOUT`, 3 s), the RPC timeout of the channel and exchange declaration and `confirm_select` (`RABBITMQ_READ_WRITE_TIMEOUT`, 60 s) and the confirm wait (`RABBITMQ_CONFIRM_TIMEOUT`, 5 s); the declaration happens when the process opens its channel, later publishes of the same process pay the confirm wait only. A confirm that arrives after the timeout means the broker took the event while the relay recorded a failure: the next attempt publishes it again, a duplicate the consumer absorbs.
- **The consumer exits on connection loss** (`leads:notify-dealer` does not reconnect) and must be restarted by a supervisor. Nothing in this repository supervises it: it is not a compose service. A handler that is slower than twice the heartbeat (`RABBITMQ_HEARTBEAT`, 30 s) can miss heartbeats and lose the connection, which also ends the process; the unacked message is redelivered.
- **The mail is sent inside the transaction that holds the lead row lock.** With `MAIL_MAILER=log` that is instantaneous. Before a real SMTP transport this must be revisited (ADR 0069), for example with a short transaction that marks the lead as sending first.
- **The delivery count comes from the `x-death` headers on the message.** Anyone who can publish to the work queue can forge them, so the broker credentials are the trust boundary.
- **`next_attempt_at` uses the clock of the application.** Clock skew between hosts only shifts the retry times.

## What was proven where

Against a real RabbitMQ, by hand (the commands above, the `rabbitmq` profile): the topology declaration, the relay publishing an event, the consumer handling it, a duplicate absorbed, a poison message in the dead-letter queue, the retry path ending in the dead-letter queue after 5 deliveries, SIGTERM of the consumer after the message in hand, the replay, and a relay failure.

Only against mocked channels in `make test`: the ack-after-commit order, the nack without requeue, the mandatory publish and the confirm and timeout handling, the `x-death` parsing, the dead-letter copy before the ack, the replay's fresh headers and its stop at a failed republish, the classification of a bus failure (`EventBusUnavailable`) from the library's exceptions, and the heartbeat and reconnect behaviour (not tested at all). The parking, the due scan, `outbox:retry-failed` and `events:prune` run against the database only. Two relays or two consumers at once are tested with two database connections or processes (`tests/Feature/Concurrency`), not through the broker.

The commands added later (`outbox:retry-failed`, `events:prune`, the parking and the stop rule) were not repeated against the broker.

## Tests

`make test` needs no broker: the broker side is tested against mocked channels (`tests/Unit/Events`), the relay and the consumer logic against the database (`tests/Feature/Events`), and the two properties that need real concurrency with two database connections or two processes in `tests/Feature/Concurrency` (`OutboxRelayLockTest`, `NotifyDealerLockTest`). The path through a real broker is run by hand, as described above and in the runbook.
