<?php

namespace App\Shared\Llm;

/**
 * Makes an error message safe to store in `llm_calls` and to log: an email address and a run of digits that can be a
 * phone number are masked and the text is cut. A provider's error message can echo a part of the request, which holds
 * what a user typed; an adapter is told to keep it out (LlmException) and this is the second line, not the first.
 */
final class LlmErrorText
{
    public const int MAX_CHARS = 200;

    public static function sanitise(string $message): string
    {
        $text = preg_replace('/[^\s@<>"\']+@[^\s@<>"\']+\.[^\s@<>"\']+/u', '[email]', $message) ?? '';
        $text = preg_replace('/\+?\d[\d\s().-]{4,}\d/u', '[number]', $text) ?? '';

        return mb_substr($text, 0, self::MAX_CHARS);
    }
}
