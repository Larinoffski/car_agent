<?php

namespace App\Shared\Events;

use App\Shared\Llm\LlmErrorText;
use Throwable;

/**
 * What of a failure of the relay or the consumer may be stored and logged: the short class name and the message with
 * email addresses and phone-like numbers masked, cut to a bound. The event payloads hold no contact details, so a
 * message that echoes one is not expected; this is the second line.
 */
final class FailureText
{
    public const int MAX_CHARS = 240;

    public static function of(Throwable $failure): string
    {
        return mb_substr(class_basename($failure).': '.LlmErrorText::sanitise($failure->getMessage()), 0, self::MAX_CHARS);
    }
}
