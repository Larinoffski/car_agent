<?php

use App\Modules\Listings\Enums\SearchMode;
use App\Modules\Listings\Models\Listing;
use App\Modules\Listings\Search\ListingSearch;

it('rejects a limit below 1 or above the maximum in every mode', function (SearchMode $mode, int $limit) {
    expect(fn () => app(ListingSearch::class)->search($mode, 'zephyr', $limit))
        ->toThrow(InvalidArgumentException::class, 'limit');
})->with(SearchMode::cases())->with([0, -1, 51]);

it('accepts the limits 1 and 50 in every mode', function (SearchMode $mode, int $limit) {
    Listing::factory()->create(['description' => 'zephyr']);

    expect(app(ListingSearch::class)->search($mode, '!!!', $limit))->toBe([]);
})->with(SearchMode::cases())->with([1, 50]);
