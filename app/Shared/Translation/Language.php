<?php

namespace App\Shared\Translation;

/**
 * The languages the application searches in, in one place (ADR 0061). English is the language the data is written in
 * (the source of every translation); the others are produced from it at write time.
 */
enum Language: string
{
    case En = 'en';
    case Fr = 'fr';
    case Es = 'es';

    /** The PostgreSQL text search configuration that parses text of this language. */
    public function textSearchConfig(): string
    {
        return match ($this) {
            self::En => 'english',
            self::Fr => 'french',
            self::Es => 'spanish',
        };
    }

    /** @return list<self> The languages that are produced from the source, in the order of the enum. */
    public static function targets(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $language): bool => ! $language->isSource()));
    }

    /** True for the language the data is stored in; a translation row exists for the others only. */
    public function isSource(): bool
    {
        return $this === self::En;
    }

    public function label(): string
    {
        return match ($this) {
            self::En => 'English',
            self::Fr => 'French',
            self::Es => 'Spanish',
        };
    }
}
