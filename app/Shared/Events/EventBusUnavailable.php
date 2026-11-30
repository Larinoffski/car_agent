<?php

namespace App\Shared\Events;

/**
 * The bus itself failed, not the event: the broker is unreachable, closed the connection or channel, or did not answer
 * in time (a missing confirm included). Every other event would fail the same way, so the relay stops its run at one
 * (ADR 0068); it does not count towards the attempt limit.
 */
final class EventBusUnavailable extends EventBusFailure {}
