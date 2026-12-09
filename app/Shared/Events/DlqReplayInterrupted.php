<?php

namespace App\Shared\Events;

use RuntimeException;
use Throwable;

/** A replay that stopped at a failed republish. The message of that failure is the previous exception; $moved messages were moved before it. */
final class DlqReplayInterrupted extends RuntimeException
{
    public function __construct(public readonly int $moved, Throwable $previous)
    {
        parent::__construct('The replay of the dead-letter queue stopped after '.$moved.' message(s).', 0, $previous);
    }
}
