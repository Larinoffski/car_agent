<?php

namespace App\Modules\Listings\Search;

use App\Modules\Listings\Enums\ListingStatus;

/**
 * The equality filters every search mode applies, and the rule that only active listings are searched.
 */
final class ListingSearchFilters
{
    /** Filters a search accepts; anything else in the input is ignored. */
    private const array COLUMNS = ['make', 'model', 'body_type', 'transmission', 'fuel_type', 'dealer_id'];

    /**
     * @param  array<string, string|int>  $filters  Column => value.
     * @return array<string, string|int> The accepted filters plus `status = active`.
     */
    public static function forActiveListings(array $filters): array
    {
        return [...array_intersect_key($filters, array_flip(self::COLUMNS)), 'status' => ListingStatus::Active->value];
    }

    /**
     * Conditions for a raw SQL WHERE clause, each starting with AND. Column names come from the fixed list
     * above, never from input; values are bindings.
     *
     * @param  array<string, string|int>  $filters  As returned by forActiveListings().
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
