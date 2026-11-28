<?php

namespace App\Shared\Search;

/**
 * Equality filters for a raw SQL WHERE clause, shared by every search over PostgreSQL.
 */
final class EqualityFilters
{
    /**
     * Conditions each starting with AND. The keys are column references taken from a fixed list in code, never
     * from input (they are put into the SQL as they are); the values are bindings.
     *
     * @param  array<string, string|int>  $filters  Column reference => value.
     * @return array{string, list<string|int>}
     */
    public static function sql(array $filters): array
    {
        $sql = '';
        $bindings = [];
        foreach ($filters as $column => $value) {
            $sql .= " AND {$column} = ?";
            $bindings[] = $value;
        }

        return [$sql, $bindings];
    }
}
