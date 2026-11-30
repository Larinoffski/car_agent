<?php

use App\Modules\Listings\Benchmark\ListEndpointQueryCapture;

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
