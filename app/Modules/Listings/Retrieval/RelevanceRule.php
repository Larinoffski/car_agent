<?php

namespace App\Modules\Listings\Retrieval;

use InvalidArgumentException;

/**
 * One condition of a golden query's relevance rule, evaluated by the database. The shapes, as they appear in
 * resources/retrieval/golden-queries.json:
 *
 *   {"column": "body_type", "in": ["suv", "wagon"]}   column is make, model, body_type, transmission or fuel_type
 *   {"column": "year", "gte": 2020}                   and/or "lte"
 *   {"title_contains": "Sport"}                       case-insensitive substring of the title
 *   {"description_contains": "heated seats"}          case-insensitive substring of the description
 *   {"description_contains_any": ["towing", "hitch"]} at least one of the substrings
 */
final readonly class RelevanceRule
{
    private const array COLUMNS = ['make', 'model', 'body_type', 'transmission', 'fuel_type'];

    private const array SHAPES = ['in', 'gte', 'lte', 'title_contains', 'description_contains', 'description_contains_any'];

    /** @param  array<mixed>  $spec */
    private function __construct(private array $spec) {}

    /** @param  array<mixed>  $spec */
    public static function fromArray(array $spec, string $where): self
    {
        $fail = static fn (string $why): never => throw new InvalidArgumentException("Golden query {$where}: rule {$why}.");

        if (isset($spec['column'])) {
            $column = $spec['column'];
            if ($column === 'year') {
                if (array_diff(array_keys($spec), ['column', 'gte', 'lte']) !== [] || array_intersect(['gte', 'lte'], array_keys($spec)) === []) {
                    $fail('on column year takes gte and/or lte');
                }
                foreach (['gte', 'lte'] as $bound) {
                    if (isset($spec[$bound]) && ! is_int($spec[$bound])) {
                        $fail("{$bound} must be an integer");
                    }
                }

                return new self($spec);
            }
            if (! in_array($column, self::COLUMNS, true)) {
                $fail('column ['.(is_scalar($column) ? (string) $column : 'non-scalar').'] is not one of year, '.implode(', ', self::COLUMNS));
            }
            $in = $spec['in'] ?? null;
            if (array_keys($spec) !== ['column', 'in'] || ! is_array($in) || $in === [] || array_filter($in, 'is_string') !== $in) {
                $fail("on column {$column} needs a non-empty list of strings in [in]");
            }

            return new self($spec);
        }

        $shapes = array_values(array_intersect(array_keys($spec), self::SHAPES));
        if (count($spec) !== 1 || count($shapes) !== 1) {
            $fail('must have exactly one known shape, got ['.implode(', ', array_map('strval', array_keys($spec))).']');
        }
        $shape = $shapes[0];
        $value = $spec[$shape];
        if (in_array($shape, ['title_contains', 'description_contains'], true) && (! is_string($value) || trim($value) === '')) {
            $fail("{$shape} must be a non-empty string");
        }
        if ($shape === 'description_contains_any' && (! is_array($value) || $value === [] || array_filter($value, static fn (mixed $v): bool => is_string($v) && trim($v) !== '') !== $value)) {
            $fail('description_contains_any must be a non-empty list of non-empty strings');
        }
        if (in_array($shape, ['in', 'gte', 'lte'], true)) {
            $fail("[{$shape}] needs a column");
        }

        return new self($spec);
    }

    /**
     * @return array{string, list<string|int>} A SQL condition on listings and its bindings.
     */
    public function sql(): array
    {
        $spec = $this->spec;

        if (isset($spec['column']) && $spec['column'] === 'year') {
            $parts = [];
            /** @var list<int> $bindings */
            $bindings = [];
            foreach (['gte' => '>=', 'lte' => '<='] as $bound => $operator) {
                if (isset($spec[$bound]) && is_int($spec[$bound])) {
                    $parts[] = "year {$operator} ?";
                    $bindings[] = $spec[$bound];
                }
            }

            return [implode(' AND ', $parts), $bindings];
        }

        if (isset($spec['column'])) {
            /** @var string $column */
            $column = $spec['column'];
            /** @var list<string> $in */
            $in = $spec['in'];

            return ["{$column} IN (".implode(', ', array_fill(0, count($in), '?')).')', $in];
        }

        if (isset($spec['title_contains'])) {
            return ['title ILIKE ?', [self::like(is_string($spec['title_contains']) ? $spec['title_contains'] : '')]];
        }
        if (isset($spec['description_contains'])) {
            return ['description ILIKE ?', [self::like(is_string($spec['description_contains']) ? $spec['description_contains'] : '')]];
        }

        /** @var list<string> $any */
        $any = $spec['description_contains_any'];

        return ['('.implode(' OR ', array_fill(0, count($any), 'description ILIKE ?')).')', array_map(self::like(...), $any)];
    }

    private static function like(string $phrase): string
    {
        return '%'.addcslashes($phrase, '\\%_').'%';
    }
}
