# 0071. Rows are locked in one global order, and multi-row writers fail fast on a lock wait

## Status

Accepted

## Date

2026-11-29

## Context

`NotifyDealer` locks one lead (ADR 0069). Two new writers lock several: `listings:mark-sold` closes the new leads of a listing it marks sold, `leads:close-stale` closes new leads older than a cutoff. Two transactions that lock the same two leads in opposite order deadlock; PostgreSQL ends one of them with `40P01` after `deadlock_timeout`. `tests/Feature/Concurrency/LeadDeadlockTest.php` reproduces it with two real connections. A writer that waits for a lock a slow mail holds should also not hang.

## Decision

- One global order for the rows these paths lock: the conversation row (only `PendingActionService::confirm`), then the listing row, then lead rows in ascending id, all leads in one `SELECT ... ORDER BY id FOR UPDATE` statement. The order lives in one class, `App\Modules\Leads\Locking\LeadLocks` (`transaction`, `lockListing`, `lockNewLeads`); every writer of several leads goes through it.
- `NotifyDealer` locks one lead and takes no listing lock (it reads the listing and the dealer, which never waits), so it fits the order. `PendingActionService::confirm` takes a shared lock on the listing before it checks that the listing is active, after the conversation lock; so a confirmation either commits before `listings:mark-sold` locks the listing and its lead is closed with the others, or waits and finds the listing sold. Without the lock it could create a lead for a listing that was just marked sold.
- On meeting a lead that `NotifyDealer` (or another writer) holds: `listings:mark-sold` waits, because the listing must not be left sold beside a `new` lead; `leads:close-stale` skips it (`FOR UPDATE SKIP LOCKED`), because the lead is being dealt with and a failure leaves it for the next run. When the wait of `mark-sold` ends the lead is `sent` and is not closed. The first to lock a lead decides: a lead is never both `sent` and `closed`.
- A lead closed before its event was consumed is not mailed: `NotifyDealer` records the event as handled (the caller acks it) and logs why, with the ids only.
- The writers run in `LeadLocks::transaction`, which sets `lock_timeout` (`LEADS_LOCK_TIMEOUT_MS`, 3000) for the transaction. A lock not granted in time raises `LeadLocksBusy`, the transaction is rolled back and nothing changed; the command prints it and exits non-zero.
- `LeadStatus::Closed` is a new status; the check constraint on `leads.status` is replaced as `NOT VALID` and then validated, so the table is not scanned under the exclusive lock.

## Alternatives considered

- Retrying on `40P01`: hides a design fault and repeats work; the order removes the cycle.
- `SKIP LOCKED` in `mark-sold`: leaves a `new` lead on a sold listing when the mail fails and the lead stays `new`.
- Waiting in `close-stale`: a batch job stuck behind a mail, and failing the whole batch for a lead that is in flight.
- Advisory locks on the listing: a second mechanism beside row locks; the listing row is already there to lock.
- No lock in `confirm`: a lead for a sold listing is possible.
- A `lock_timeout` on `NotifyDealer` too: it holds its lock for the duration of the mail and a timeout would turn a slow transport into retries; ADR 0069 already names that limit.

## Consequences

- A new path that locks more than one of these rows must go through `LeadLocks` and keep the order; the order is tested with writers that overlap on the same leads for many rounds and with a deliberately reversed order that deadlocks.
- `mark-sold` can fail after waiting `LEADS_LOCK_TIMEOUT_MS` when a mail takes longer; the bound has to exceed the mail transport timeout to avoid that, and the command can be run again.
- Closing a lead is final: nothing reopens it except the `down()` of the migration.
