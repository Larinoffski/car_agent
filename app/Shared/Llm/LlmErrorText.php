<?php

namespace App\Shared\Llm;

use Throwable;

/**
 * Decides what of a failure may be stored in `llm_calls` and logged (ADR 0064). Only the message of an LlmException
 * is: its contract forbids request and response text, and it is masked and cut here as a second line. The message of
 * any other throwable (an HTTP client or SDK exception carries the URL and a snippet of the response, which can echo
 * what a user typed) is never taken: such a failure is recorded by its class name only. The relay and the consumer of
 * domain events apply the same rule to their own exception types in FailureText, which reuses sanitise().
 */
final class LlmErrorText
{
    public const int MAX_CHARS = 200;

    /** @return string|null The sanitised message of an LlmException; null for any other throwable. */
    public static function of(Throwable $failure): ?string
    {
        return $failure instanceof LlmException ? self::sanitise($failure->getMessage()) : null;
    }

    /** Masks an email address and a run of digits that can be a phone number, and cuts the text. */
    public static function sanitise(string $message): string
    {
        $text = preg_replace('/[^\s@<>"\']+@[^\s@<>"\']+\.[^\s@<>"\']+/u', '[email]', $message) ?? '';
        $text = preg_replace('/\+?\d[\d\s().-]{4,}\d/u', '[number]', $text) ?? '';

        return mb_substr($text, 0, self::MAX_CHARS);
    }
}
