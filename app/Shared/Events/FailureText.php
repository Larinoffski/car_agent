<?php

namespace App\Shared\Events;

use App\Shared\Llm\LlmErrorText;
use Throwable;

/**
 * What of a failure of the relay or the consumer may be stored (`outbox_events.last_error`), sent (the `x-failure`
 * header, readable by anyone with broker access) and logged. The same policy as LlmErrorText (ADR 0064): the message
 * of a throwable that this codebase wrote and that holds no payload (PoisonMessage, EventBusFailure) is kept, masked
 * and cut by LlmErrorText::sanitise; any other throwable (a QueryException carries the SQL and its bindings, a mailer
 * exception an address and a subject) is recorded by its short class name and its SQLSTATE or code only.
 */
final class FailureText
{
    public const int MAX_CHARS = 240;

    public static function of(Throwable $failure): string
    {
        $class = class_basename($failure);
        if ($failure instanceof PoisonMessage || $failure instanceof EventBusFailure) {
            return mb_substr($class.': '.LlmErrorText::sanitise($failure->getMessage()), 0, self::MAX_CHARS);
        }

        $code = (string) $failure->getCode();

        // A code is an SQLSTATE or an error number; anything else is not taken.
        return preg_match('/^[A-Za-z0-9]{1,10}$/', $code) === 1 && $code !== '0' ? "{$class} (code {$code})" : $class;
    }
}
