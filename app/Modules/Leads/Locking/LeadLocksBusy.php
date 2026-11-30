<?php

namespace App\Modules\Leads\Locking;

use RuntimeException;

/** A writer waited longer than `leads.lock_timeout_ms` for a row another transaction holds. Its transaction was rolled back; nothing changed. */
class LeadLocksBusy extends RuntimeException {}
