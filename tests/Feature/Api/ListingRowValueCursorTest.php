<?php

use App\Modules\Listings\Enums\ListingStatus;
use App\Modules\Listings\Models\Listing;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;

// The controller adds a row-value bound, `(created_at, id) < (?, ?)`, next to the OR that cursorPaginate writes, so that PostgreSQL can
// start the index scan at the cursor (ADR 0070). The two are equivalent: every page must be what cursorPaginate alone returns.

const ROW_VALUE_PER_PAGE = 4;

/** 30 active listings that tie on created_at and on price_cents in groups, plus sold ones that must never appear. */
function tiedListings(): void
{
    foreach (range(0, 29) as $i) {
        Listing::factory()->create([
            'created_at' => now()->startOfHour()->subHours(intdiv($i, 10))->format('Y-m-d H:i:s'),
            'price_cents' => 1_000_000 + 500_000 * ($i % 3),
            'status' => ListingStatus::Active,
        ]);
    }
    Listing::factory()->count(3)->create(['status' => ListingStatus::Sold]);
}

/** The page cursorPaginate alone returns for the same sort and cursor: the reference the bound must not change. */
function referencePage(string $sort, ?string $cursor): array
{
    $query = Listing::query()->withoutEmbedding()->where('status', ListingStatus::Active);
    match ($sort) {
        'newest' => $query->orderByDesc('created_at')->orderByDesc('id'),
        'price_asc' => $query->orderBy('price_cents')->orderBy('id'),
        'price_desc' => $query->orderByDesc('price_cents')->orderByDesc('id'),
    };
    $page = $query->cursorPaginate(ROW_VALUE_PER_PAGE, cursor: $cursor === null ? null : Cursor::fromEncoded($cursor));

    return [
        'ids' => $page->getCollection()->pluck('id')->all(),
        'next' => $page->nextCursor()?->encode(),
        'prev' => $page->previousCursor()?->encode(),
    ];
}

/** @return array{ids: list<int>, next: ?string, prev: ?string} */
function endpointPage(string $sort, ?string $cursor): array
{
    $uri = '/api/v1/listings?per_page='.ROW_VALUE_PER_PAGE."&sort=$sort".($cursor === null ? '' : "&cursor=$cursor");
    $json = test()->getJson($uri)->assertOk()->json();

    return ['ids' => array_column($json['data'], 'id'), 'next' => $json['meta']['next_cursor'], 'prev' => $json['meta']['prev_cursor']];
}

it('returns the same ids and cursors as cursorPaginate alone, forwards to the end and backwards to the start', function (string $sort) {
    tiedListings();

    $cursor = null;
    $forward = [];
    $last = null;
    do {
        $page = endpointPage($sort, $cursor);
        expect($page)->toBe(referencePage($sort, $cursor));
        array_push($forward, ...$page['ids']);
        $last = $page;
        $cursor = $page['next'];
    } while ($cursor !== null);

    expect($forward)->toHaveCount(30)->and(array_unique($forward))->toHaveCount(30);

    $backward = [];
    $cursor = $last['prev'];
    $pages = 0;
    while ($cursor !== null) {
        $page = endpointPage($sort, $cursor);
        expect($page)->toBe(referencePage($sort, $cursor));
        array_unshift($backward, ...$page['ids']);
        $cursor = $page['prev'];
        $pages++;
    }

    expect($backward)->toBe(array_slice($forward, 0, count($backward)))->and($pages)->toBeGreaterThan(1);
})->with(['newest', 'price_asc', 'price_desc']);

it('adds the row-value bound when the request carries a cursor, with the operator of the sort and of the direction', function (string $sort, string $columns, string $forward, string $backward) {
    tiedListings();
    $next = endpointPage($sort, null)['next'];
    $prev = endpointPage($sort, $next)['prev'];

    $sqlOf = function (string $cursor) use ($sort): string {
        DB::enableQueryLog();
        endpointPage($sort, $cursor);
        $sql = collect(DB::getQueryLog())->pluck('query')->first(fn (string $q) => str_contains($q, 'from "listings"') && str_contains($q, 'order by'));
        DB::flushQueryLog();
        DB::disableQueryLog();

        return (string) $sql;
    };

    expect($sqlOf($next))->toContain("($columns) $forward (?, ?)")->not->toContain("($columns) $backward (?, ?)")
        ->and($sqlOf($prev))->toContain("($columns) $backward (?, ?)")->not->toContain("($columns) $forward (?, ?)");
})->with([
    'newest' => ['newest', '"created_at", "id"', '<', '>'],
    'price_asc' => ['price_asc', '"price_cents", "id"', '>', '<'],
    'price_desc' => ['price_desc', '"price_cents", "id"', '<', '>'],
]);

it('adds no row-value comparison without a cursor', function () {
    tiedListings();

    DB::enableQueryLog();
    endpointPage('newest', null);
    $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
    DB::disableQueryLog();

    expect($queries)->toContain('from "listings"')->not->toContain('"id") <')->not->toContain('"id") >');
});

it('answers a forged cursor with 422 and never reaches the row-value query', function (string $sort, array $parameters) {
    DB::enableQueryLog();
    $this->getJson("/api/v1/listings?sort=$sort&cursor=".rowValueForgedCursor($parameters))->assertUnprocessable()->assertJsonValidationErrors('cursor');
    $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
    DB::disableQueryLog();

    expect($queries)->not->toContain('from "listings"');
})->with([
    'sql in the date' => ['newest', ['created_at' => "2026-01-01 00:00:00') or (1=1", 'id' => 1, '_pointsToNextItems' => true]],
    'price cursor on the newest sort' => ['newest', ['price_cents' => 5, 'id' => 1, '_pointsToNextItems' => true]],
    'date cursor on a price sort' => ['price_desc', ['created_at' => '2026-01-01 00:00:00', 'id' => 1, '_pointsToNextItems' => false]],
    'direction is text' => ['price_asc', ['price_cents' => 5, 'id' => 1, '_pointsToNextItems' => 'yes']],
]);

function rowValueForgedCursor(array $parameters): string
{
    return rtrim(strtr(base64_encode((string) json_encode($parameters)), '+/', '-_'), '=');
}
