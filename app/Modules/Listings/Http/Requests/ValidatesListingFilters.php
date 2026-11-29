<?php

namespace App\Modules\Listings\Http\Requests;

use App\Modules\Listings\Search\ListingSearchRules;
use App\Shared\Http\RejectsUnsafeText;

/**
 * The equality filters that GET /api/v1/listings and GET /api/v1/listings/search share, and (through
 * RejectsUnsafeText) the text rule.
 * For a FormRequest.
 */
trait ValidatesListingFilters
{
    use RejectsUnsafeText;

    /** @return array<string, list<mixed>> */
    private function filterRules(): array
    {
        return ListingSearchRules::filters();
    }
}
