<?php

namespace App\Shared;

use RuntimeException;

/**
 * Thrown by every stub implementation of a swap point (ADR 0022): the option is selected, but nothing backs it yet.
 */
final class DriverNotImplemented extends RuntimeException
{
    public static function for(string $concern, string $driver): self
    {
        return new self("The [{$driver}] driver for {$concern} is not implemented: it is a stub. Select another driver or implement it.");
    }
}
