<?php

namespace App\Shared\Events;

use RuntimeException;

/**
 * A publish that the broker did not take: not confirmed, nacked or returned as unroutable. The message is written by
 * this codebase and names an event id, a queue and a timeout, never a payload, so FailureText may keep it.
 */
final class EventBusFailure extends RuntimeException {}
