<?php

namespace Tests\Evals\Support;

use InvalidArgumentException;

/**
 * Cases are data, but listing and document ids are assigned by the database, so a case names them: `{listing:camry}`,
 * `{doc:warranty}`. A string that is exactly one placeholder becomes the id as an integer (for an id in a tool
 * input or in an expectation); a placeholder inside a longer text becomes its digits.
 */
final class Placeholders
{
    private const string PATTERN = '/\{(listing|doc):([a-z0-9_]+)\}/';

    public static function resolve(mixed $value, EvalWorld $world): mixed
    {
        if (is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::resolve($item, $world), $value);
        }
        if (! is_string($value)) {
            return $value;
        }
        if (preg_match('/^'.trim(self::PATTERN, '/').'$/', $value, $match) === 1) {
            return self::id($match[1], $match[2], $world);
        }

        return preg_replace_callback(self::PATTERN, static fn (array $m): string => (string) self::id($m[1], $m[2], $world), $value) ?? $value;
    }

    private static function id(string $kind, string $name, EvalWorld $world): int
    {
        $ids = $kind === 'listing' ? $world->listings : $world->documents;

        return $ids[$name] ?? throw new InvalidArgumentException("The placeholder {{$kind}:{$name}} names nothing in the eval world.");
    }
}
