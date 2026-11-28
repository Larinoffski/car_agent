<?php

use App\Modules\Listings\Enums\BodyType;
use App\Modules\Listings\Enums\FuelType;
use App\Modules\Listings\Enums\ListingStatus;
use App\Modules\Listings\Enums\Transmission;
use App\Modules\Listings\Models\Dealer;
use App\Modules\Listings\Models\Listing;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('casts the enum columns of a listing to backed enums', function () {
    $listing = Listing::factory()->create([
        'body_type' => 'suv',
        'transmission' => 'manual',
        'fuel_type' => 'plug_in_hybrid',
    ])->fresh();

    expect($listing->body_type)->toBe(BodyType::Suv)
        ->and($listing->transmission)->toBe(Transmission::Manual)
        ->and($listing->fuel_type)->toBe(FuelType::PlugInHybrid)
        ->and($listing->status)->toBe(ListingStatus::Active);
});

it('stores the price as integer cents', function () {
    $listing = Listing::factory()->create(['price_cents' => 2499999]);

    $stored = DB::table('listings')->where('id', $listing->id)->value('price_cents');

    expect($stored)->toBeInt()->toBe(2499999)
        ->and($listing->fresh()?->price_cents)->toBeInt()->toBe(2499999)
        ->and(DB::selectOne("select data_type from information_schema.columns where table_name = 'listings' and column_name = 'price_cents'"))
        ->data_type->toBe('bigint');
});

it('links a listing to its dealer and back', function () {
    $dealer = Dealer::factory()->create();
    $listing = Listing::factory()->for($dealer)->create();

    expect($listing->dealer->is($dealer))->toBeTrue()
        ->and($dealer->listings)->toHaveCount(1);
});

it('refuses a listing without an existing dealer', function () {
    Listing::factory()->create(['dealer_id' => 999999]);
})->throws(QueryException::class);

it('refuses a status or body type the enums do not know', function () {
    $row = Listing::factory()->make()->getAttributes();
    $row['dealer_id'] = Dealer::factory()->create()->id;
    $row['body_type'] = 'sedan';
    $row['transmission'] = 'automatic';
    $row['fuel_type'] = 'diesel';
    $row['status'] = 'archived';

    DB::table('listings')->insert($row);
})->throws(QueryException::class);

it('keeps a two-letter province on a dealer', function () {
    $dealer = Dealer::factory()->create();

    expect($dealer->province)->toMatch('/^[A-Z]{2}$/');
});

it('indexes the foreign key columns', function () {
    $indexed = fn (string $table, string $column): bool => DB::table('pg_indexes')
        ->where('tablename', $table)
        ->where('indexdef', 'like', "%($column)%")
        ->exists();

    expect($indexed('listings', 'dealer_id'))->toBeTrue()
        ->and($indexed('leads', 'listing_id'))->toBeTrue();
});
