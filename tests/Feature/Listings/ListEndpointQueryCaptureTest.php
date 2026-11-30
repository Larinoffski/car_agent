<?php

use App\Modules\Listings\Benchmark\ListEndpointQueryCapture;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

it('captures the SQL the list endpoint runs for the given parameters, without running it', function () {
    $sql = app(ListEndpointQueryCapture::class)->capture('/api/v1/listings', ['body_type' => 'suv', 'sort' => 'price_asc']);

    expect($sql)->toContain('from "listings"')
        ->toContain('"status" = \'active\'')
        ->toContain('"body_type" = \'suv\'')
        ->toContain('order by "price_cents" asc, "id" asc');
});

it('captures the lookup of a single listing', function () {
    $sql = app(ListEndpointQueryCapture::class)->capture('/api/v1/listings/7', []);

    expect($sql)->toContain('"listings"."id" = 7');
});

it('fails when the endpoint runs no query, for example on a rejected parameter', function () {
    app(ListEndpointQueryCapture::class)->capture('/api/v1/listings', ['sort' => 'nonsense']);
})->throws(RuntimeException::class);

it('substitutes the bindings into the SQL: a quote is doubled, a date is quoted, an integer is not', function () {
    $cursor = (new Cursor(['created_at' => '2026-01-02 03:04:05', 'id' => 77]))->encode();

    $sql = app(ListEndpointQueryCapture::class)->capture('/api/v1/listings', ['make' => "O'Brien", 'year_min' => 2015, 'cursor' => $cursor]);

    expect($sql)->toContain("\"make\" = 'O''Brien'")
        ->toContain('"year" >= 2015')
        ->toContain("\"created_at\" < '2026-01-02 03:04:05'")
        ->toContain('"id" < 77');
});

it('returns the query that targets listings, not an earlier one of the request', function () {
    Route::get('/probe/earlier', function () {
        DB::select('select * from "cache" where "key" = ?', ['limiter']);

        return DB::select('select * from "listings" where "id" = ?', [5]);
    });

    $sql = app(ListEndpointQueryCapture::class)->capture('/probe/earlier', []);

    expect($sql)->toBe('select * from "listings" where "id" = 5');
});

it('fails loudly when the request runs queries but none targets listings', function () {
    Route::get('/probe/none', fn () => DB::select('select * from "cache"'));

    app(ListEndpointQueryCapture::class)->capture('/probe/none', []);
})->throws(RuntimeException::class, 'no query that targets listings');

it('fails loudly when more than one query targets listings', function () {
    Route::get('/probe/two', function () {
        DB::select('select * from "listings" where "id" = ?', [1]);

        return DB::select('select count(*) from "listings"');
    });

    app(ListEndpointQueryCapture::class)->capture('/probe/two', []);
})->throws(RuntimeException::class, 'more than one query');

it('captures the row-value bound the controller adds for a cursor, so a deep page is explained as the endpoint runs it', function () {
    $cursor = (new Cursor(['created_at' => '2026-01-02 03:04:05', 'id' => 77]))->encode();

    $sql = app(ListEndpointQueryCapture::class)->capture('/api/v1/listings', ['cursor' => $cursor]);

    expect($sql)->toContain('("created_at", "id") < (\'2026-01-02 03:04:05\', 77)');
});
