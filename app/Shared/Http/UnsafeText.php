<?php

namespace App\Shared\Http;

/**
 * The one definition of text PostgreSQL cannot store: a NUL byte or invalid UTF-8. The REST requests (RejectsUnsafeText)
 * and the GraphQL queries both ask it.
 */
final class UnsafeText
{
    public static function in(mixed $value): bool
    {
        return is_string($value) && (str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8'));
    }
}
