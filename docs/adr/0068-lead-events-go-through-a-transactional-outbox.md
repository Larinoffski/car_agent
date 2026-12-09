# 0068. A lead event is written to a transactional outbox and relayed at least once

## Status

Accepted

## Date

2026-11-29

## Context

A confirmed lead must reach the dealer. Publishing to a broker inside the request cannot be made atomic with the database commit: publish first and the lead may roll back (an event for a lead that does not exist); commit first and the process may die before the publish (a lead nobody hears about). The `EventBus` contract (ADR 0022) says nothing about either.

## Decision

- `PendingActionService::confirm` writes a `lead.created` row to the table `outbox_events` in the same transaction that creates the lead, through `App\Shared\Outbox\Outbox::record`, which refuses to run outside a transaction. A rollback removes both; a commit keeps both.
- The payload holds identifiers only: `lead_id`, `listing_id`, `dealer_id`. The consumer reads the contact details from the database, so they are not copied into another table, a broker message or a log line.
- Each row has a UUID `event_id` (unique), the idempotency key of every consumer, `occurred_at`, `published_at` (null until published), `attempts`, a sanitised and bounded `last_error` and `next_attempt_at`. A partial index on `(next_attempt_at, id) WHERE published_at IS NULL` serves the relay.
- `php artisan outbox:relay {--once} {--batch=}` takes due unpublished rows with `FOR UPDATE SKIP LOCKED`, publishes each through the `EventBus` contract and marks it published. The transaction is per event: the one row being published is locked for the duration of the publish (bounded by the sum of the connect timeout, the channel and exchange declaration RPC timeout and the confirm wait, not by the confirm timeout alone), and relays that run side by side take different rows. A claim-then-publish scheme with a lease column was not chosen: it frees the row during the publish but needs a lease timeout and a reaper.
- A failed publish records the error, increments `attempts` and sets `next_attempt_at` to `base * 2^(attempts-1)` seconds ahead, capped (`outbox.backoff_base_seconds` 5, `outbox.backoff_max_seconds` 300). `last_error` holds the class (and SQLSTATE or code) of an arbitrary throwable and the sanitised message only of `PoisonMessage` and `EventBusFailure`, the policy of ADR 0064. A failure of the event does not end the run: the next due event is tried. A failure of the bus itself, `EventBusUnavailable` (unreachable, closed connection or channel, no confirm in time), ends the run, since every other event would fail the same way; the rule is by exception type. After `outbox.max_attempts` (10) failures of the event's own the row is parked: `failed_at` is set, the partial index leaves it out, and it is logged once at error level. A failure of the bus never parks an event. `outbox:retry-failed {--id=}` re-arms parked rows with a fresh attempt count.
- Delivery is at-least-once: a crash between the publish and the commit leaves the row unpublished and the next run publishes the same `event_id` again. Consumers must tolerate that (ADR 0069).
- Ordering is per event only. A failed event waits for its backoff while later ones go ahead, and several relays run at once. The one consumer of the MVP reads the current state of the lead, not a sequence of changes, so no global order is needed.
- With `EVENT_BUS_DRIVER=log` (the default) the relay works without a broker: the event is logged and marked published. The scheduler (`routes/console.php`) runs `outbox:relay --once` every minute, like `conversations:purge`, so a stack without a long-running worker still delivers; where lower latency matters the command runs without `--once` as a service and stops on SIGTERM between two events.

## Alternatives considered

- Publish after commit in the request: loses the event when the process dies in between; the failure is silent.
- Publish before commit: announces leads that may roll back.
- Laravel queued jobs as the outbox: the job would be dispatched inside the transaction to the same database, but then it is a job and not an event on the bus, and the `EventBus` contract (ADR 0022) would be bypassed.
- Change data capture from the write-ahead log: no polling latency, but a component the MVP does not have.
- Lease column instead of a row lock held during the publish: see above.

## Consequences

- A confirm that arrives after the timeout means the broker took an event the relay recorded as failed: the next attempt publishes a duplicate. The relay holds the row lock and a transaction for as long as the publish takes.
- `next_attempt_at` uses the application clock; skew between hosts only shifts retry times.
- A lead is never without its event, and an event never names a lead that does not exist.
- A consumer sees an event more than once now and then, and in no guaranteed order between events.
- Published rows are deleted by `events:prune` (daily, `outbox.retention_days`, 30); unpublished and parked rows never are. The retention must exceed the longest time a message can wait in the retry path or the dead-letter queue before a replay (ADR 0069).
- Up to one minute of latency under the scheduler alone.
