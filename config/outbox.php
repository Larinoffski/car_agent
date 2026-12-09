<?php

return [

    /*
    | The relay of the transactional outbox (ADR 0068): `outbox:relay`.
    */
    'relay' => [
        // Most events one run publishes, and the default of --batch.
        'batch' => (int) env('OUTBOX_BATCH', 100),
        // Seconds the long-running relay sleeps when nothing was published.
        'poll_seconds' => (int) env('OUTBOX_POLL_SECONDS', 2),
    ],

    // A failed event is tried again after base * 2^(attempts - 1) seconds, at most `backoff_max_seconds`.
    // An event that fails this many times for reasons of its own (not a failure of the bus: unreachable, no confirm) is parked:
    // the relay skips it and logs it once at error level until `outbox:retry-failed` re-arms it.
    'backoff_base_seconds' => (int) env('OUTBOX_BACKOFF_BASE_SECONDS', 5),
    'backoff_max_seconds' => (int) env('OUTBOX_BACKOFF_MAX_SECONDS', 300),
    // `events:prune` deletes published outbox events and processed-event records older than this. It must exceed the longest
    // time a message can sit in the retry path or the dead-letter queue before a replay (docs/events.md).
    'retention_days' => (int) env('EVENTS_RETENTION_DAYS', 30),

    'max_attempts' => (int) env('OUTBOX_MAX_ATTEMPTS', 10),

];
