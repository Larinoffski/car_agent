<?php

use App\Modules\Listings\Models\Dealer;
use App\Modules\Listings\Models\Listing;

it('returns one listing with its dealer', function () {
    $dealer = Dealer::factory()->create(['name' => 'Maple Auto', 'city' => 'Ottawa', 'province' => 'ON']);
    $listing = Listing::factory()->for($dealer)->create([
        'make' => 'Toyota', 'model' => 'RAV4', 'year' => 2020, 'mileage_km' => 54000, 'price_cents' => 2899500,
        'body_type' => 'suv', 'transmission' => 'automatic', 'fuel_type' => 'hybrid',
        'title' => '2020 Toyota RAV4 LE', 'description' => 'One owner.',
    ]);

    $this->getJson("/api/v1/listings/{$listing->id}")
        ->assertOk()
        ->assertValidResponse(200)
        ->assertJsonPath('data.id', $listing->id)
        ->assertJsonPath('data.price_cents', 2899500)
        ->assertJsonPath('data.mileage_km', 54000)
        ->assertJsonPath('data.body_type', 'suv')
        ->assertJsonPath('data.fuel_type', 'hybrid')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.dealer', ['id' => $dealer->id, 'name' => 'Maple Auto', 'city' => 'Ottawa', 'province' => 'ON']);
});

it('returns a sold listing too', function () {
    $listing = Listing::factory()->sold()->create();

    $this->getJson("/api/v1/listings/{$listing->id}")
        ->assertOk()
        ->assertValidResponse(200)
        ->assertJsonPath('data.status', 'sold');
});

it('answers 404 as JSON for a missing id', function () {
    $this->getJson('/api/v1/listings/999999')
        ->assertNotFound()
        ->assertValidResponse(404)
        ->assertJsonStructure(['message']);
});

it('answers 404 as JSON for an id that is not a number, whatever the Accept header says', function () {
    $this->get('/api/v1/listings/abc', ['Accept' => 'text/html'])
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonStructure(['message']);
});
