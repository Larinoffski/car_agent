<?php

namespace App\Modules\Listings\Retrieval;

/**
 * A query of the golden set. Its relevant listings are the active listings that pass the request filters and
 * satisfy every rule; see GoldenSet.
 */
final readonly class GoldenQuery
{
    /**
     * @param  array<string, string|int>  $filters  Passed to the search and also required of a relevant listing.
     * @param  non-empty-list<RelevanceRule>  $rules  All must hold.
     */
    public function __construct(
        public string $id,
        public string $class,
        public string $query,
        public array $filters,
        public array $rules,
    ) {}
}
