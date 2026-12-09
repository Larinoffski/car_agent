# 0069. The dealer is notified by an idempotent consumer on RabbitMQ with a retry queue and a dead-letter queue

## Status

Accepted

## Date

2026-11-29

## Context

The outbox relay delivers `lead.created` at least once and in no guaranteed order (ADR 0068). The consumer must turn that into one notification of the dealer in effect, survive a failing mail server without a retry storm, and never lose a message it cannot handle. A real dealer inbox does not exist in the MVP.

## Decision

- Topology, declared idempotently by `events:declare-topology`: the durable topic exchange `domain_events`; the work queue `leads.notify_dealer` bound with `lead.created`; the retry queue `leads.notify_dealer.retry`; the dead-letter queue `leads.notify_dealer.dlq`. The work queue dead-letters rejected messages to the retry queue and the retry queue, after its ttl (`RABBITMQ_CONSUMER_RETRY_DELAY_SECONDS`, 30), dead-letters them back to the work queue; both through the default exchange, by queue name. The consumer never sleeps.
- `leads:notify-dealer` (long-running; `--once`, `--max-messages`; SIGTERM or SIGINT finish the message in hand) uses manual acks and a bounded prefetch (`RABBITMQ_CONSUMER_PREFETCH`, 5). It acks only after the handler's transaction committed. A failure rejects the message without requeue, so it takes the retry path. The delivery number is read from the `x-death` header the broker keeps (the `count` of the entry for the work queue and the reason `rejected`); at `RABBITMQ_CONSUMER_MAX_DELIVERIES` (5) the consumer copies the message to the dead-letter queue, with an `x-failure` header, and acks it.
- A poison message (a body that is not an event envelope, a lead id that is missing or names no lead, another event name) goes to the dead-letter queue on its first delivery. A copy to the dead-letter queue is confirmed by the broker (mandatory, publisher confirms) before the original is acked: a failure of the copy leaves the message unacked.
- Idempotency by event id: `NotifyDealer` runs in one transaction that locks the lead (`SELECT ... FOR UPDATE`), looks the event id up in `processed_events` (unique on consumer and event id), sends the mail, sets the lead `sent` and records the event id. A repeated or concurrent delivery finds the record and does nothing; a lead already `sent` is not mailed under another event id either.
- The mail is sent inside the transaction, before it commits (send-then-mark). A failure of the mail rolls everything back and is retried. A crash after the mail left and before the commit gives a second mail on redelivery, never a lost one; the subject names the request (`Request #<id> about <title>`) so a dealer can recognise it. Mark-then-send would lose the mail for good when the process died after the commit, and a mail that is queued by an outbox of its own would add a second relay for a notification that does not exist yet. The lock is held for the duration of the send.
- The notification is a `LeadNotification` mailable addressed to the dealer's email, with the listing and the contact details read from the database. With the default `MAIL_MAILER=log` it is written to the log and nothing is sent: the dealers are synthetic. This is a consequence of the MVP, not a decision of its own; a real transport is a change of `MAIL_MAILER`.
- `events:replay-dlq {--limit=}` moves messages from the dead-letter queue to the work queue with a fresh history (the `x-` headers are dropped), at most as many as the queue held when it started, acking each only after the broker confirmed the copy. Running it twice is safe because the consumer is idempotent; a poison message returns to the dead-letter queue.
- The consumer and the commands that talk to the broker work only under `EVENT_BUS_DRIVER=rabbitmq`; under `log` they print that there is nothing to do and exit non-zero.

## Alternatives considered

- Retry by a sleep in the consumer: holds a prefetch slot, loses the delay when the process dies, and cannot be seen on the broker.
- A retry counter in a message header that the consumer rewrites: needs a republish and an ack; the `x-death` count is kept by the broker.
- Quorum queues with a delivery limit: dead-letter after the limit without consumer code, but no delay between deliveries and a different queue type for one queue; classic queues with a ttl give the delay.
- Mark first, then send: loses mails.
- A database table of mails to send, with a second relay: no loss and no duplicate window, but a second relay and a table for a mail the MVP only logs.
- Deduplicating by the lead status alone: does not tell a redelivery from a second event, and leaves no trace of what was handled.

## Consequences

- A lead reaches the dealer once in effect: duplicates of the event are absorbed, a failing mail is retried with a delay and ends in a queue a person can inspect and replay.
- The dealer may get a duplicate mail after a crash in a narrow window.
- Changing the retry delay needs the retry queue to be deleted first: the broker refuses a redeclaration with another ttl.
- `events:prune` deletes `processed_events` rows (and published outbox rows) older than `outbox.retention_days` (30). The retention must exceed the longest time a message can sit in the retry path or the dead-letter queue before a replay: afterwards a replayed message is no longer recognised as processed (the lead status check still prevents a second mail for a lead already `sent`).
- The consumer process exits on connection loss and must be restarted by a supervisor; nothing in this repository supervises it (it is not a compose service). A handler slower than twice the heartbeat can drop the connection.
- The mail is sent inside the transaction that holds the lead row lock. Acceptable with the log mailer; before a real SMTP transport it must be revisited, for example with a short transaction that marks the lead as sending first, so a slow server does not hold the lock.
- The delivery count is read from the `x-death` headers of the message: a publisher with broker credentials can forge them, so the broker credentials are the trust boundary.
- The `x-failure` header and the logs carry the class (and SQLSTATE) of an arbitrary failure and the message only of `PoisonMessage` and `EventBusFailure` (the policy of ADR 0064): the header is readable by anyone with broker access.
- `events:replay-dlq` stops at a failed republish, reports how many messages it moved and exits non-zero; the failed message stays in the dead-letter queue.
- What was exercised against a real RabbitMQ and what only against mocked channels is listed in `docs/events.md`.
- The messages in the dead-letter queue hold identifiers only, so it is safe to inspect.
