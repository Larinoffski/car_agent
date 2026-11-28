<?php

namespace App\Shared\Search;

use InvalidArgumentException;

/**
 * Equality filters for a raw SQL WHERE clause, shared by every search over PostgreSQL.
 */
final class EqualityFilters
{
    /**
     * Conditions each starting with AND. The keys are column references taken from a fixed list in code, never
     * from input. They are put into the SQL as they are, so a key that is not a plain identifier, optionally
     * qualified as `table.column`, is refused; the values are bindings.
     *
     * @param  array<string, string|int>  $filters  Column reference => value.
     * @return array{string, list<string|int>}
     *
     * @throws InvalidArgumentException when a key is not a plain column reference
     */
    public static function sql(array $filters): array
    {
        $sql = '';
        $bindings = [];
        foreach ($filters as $column => $value) {
            if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?\z/', (string) $column) !== 1) {
                throw new InvalidArgumentException("A filter key must be a plain column name or table.column, got [{$column}].");
            }

            $sql .= " AND {$column} = ?";
            $bindings[] = $value;
        }

        return [$sql, $bindings];
    }
}
