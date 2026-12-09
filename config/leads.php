<?php

return [

    // The writers that lock several leads (listings:mark-sold, leads:close-stale) fail instead of waiting longer than this for a
    // lock (ADR 0071). A lead is locked for as long as its mail takes to send, so the bound must exceed the mail transport timeout.
    'lock_timeout_ms' => (int) env('LEADS_LOCK_TIMEOUT_MS', 3000),

    // `leads:close-stale` closes new leads older than this many days (--days overrides), at most `close_batch` per transaction.
    'stale_days' => (int) env('LEADS_STALE_DAYS', 30),
    'close_batch' => (int) env('LEADS_CLOSE_BATCH', 500),

];
