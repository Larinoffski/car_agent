<?php

use App\Modules\Listings\Models\Listing;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// The migration builds its indexes CONCURRENTLY, which cannot run in a transaction, so these tests do not use
// RefreshDatabase: they call the migration directly and clean up by hand, like the tests in Feature/Concurrency.

const NEW_INDEXES = ['listings_active_created_idx', 'listings_active_price_idx', 'listings_active_dealer_created_idx', 'listings_make_model_year_idx', 'listings_active_spec_idx'];
const OLD_INDEXES = ['listings_created_at_id_index', 'listings_price_cents_id_index'];

function listingIndexMigration(): Migration
{
    $migration = require base_path('database/migrations/2026_11_29_150000_replace_listing_list_indexes.php');
    assert($migration instanceof Migration);

    return $migration;
}

/** @return array<string, bool> index name => valid */
function listingIndexes(): array
{
    $rows = DB::select("SELECT c.relname, i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE i.indrelid = 'listings'::regclass");

    return collect($rows)->mapWithKeys(fn (object $row): array => [$row->relname => (bool) $row->indisvalid])->all();
}

beforeEach(function () {
    $this->artisan('migrate')->assertSuccessful();
    DB::statement('TRUNCATE leads, listings, dealers RESTART IDENTITY CASCADE');
});

afterEach(function () {
    DB::statement('TRUNCATE leads, listings, dealers RESTART IDENTITY CASCADE');
    $this->artisan('migrate')->assertSuccessful();
    // Whatever a test left half-done: the state of a migrated database.
    $migration = listingIndexMigration();
    $migration->up();
});

it('runs outside a transaction, as CREATE INDEX CONCURRENTLY requires', function () {
    expect(listingIndexMigration()->withinTransaction)->toBeFalse();
});

it('leaves the new indexes valid, the old two gone and the foreign key index in place', function () {
    $indexes = listingIndexes();

    foreach (NEW_INDEXES as $name) {
        expect($indexes)->toHaveKey($name)->and($indexes[$name])->toBeTrue();
    }
    expect($indexes)->not->toHaveKeys(OLD_INDEXES)->toHaveKey('listings_dealer_id_index');
});

it('makes the new indexes partial on active listings', function () {
    $definition = DB::selectOne("SELECT indexdef FROM pg_indexes WHERE indexname = 'listings_active_created_idx'")->indexdef;

    expect($definition)->toContain('(created_at, id)')->toContain("status)::text = 'active'");
});

it('goes down to the original indexes and up again', function () {
    $migration = listingIndexMigration();

    $migration->down();
    $indexes = listingIndexes();
    foreach (OLD_INDEXES as $name) {
        expect($indexes)->toHaveKey($name)->and($indexes[$name])->toBeTrue();
    }
    expect($indexes)->not->toHaveKeys(NEW_INDEXES);

    $migration->up();
    $indexes = listingIndexes();
    foreach (NEW_INDEXES as $name) {
        expect($indexes)->toHaveKey($name)->and($indexes[$name])->toBeTrue();
    }
    expect($indexes)->not->toHaveKeys(OLD_INDEXES);
});

it('can run again over what a run that stopped half-way left behind, including an invalid index', function () {
    $migration = listingIndexMigration();
    $migration->down();
    // Two listings that a unique index on (make, model, year) rejects: CREATE UNIQUE INDEX CONCURRENTLY fails and leaves an invalid index of that name.
    Listing::factory()->count(2)->create(['make' => 'Same', 'model' => 'Same', 'year' => 2020]);
    expect(fn () => DB::statement('CREATE UNIQUE INDEX CONCURRENTLY listings_make_model_year_idx ON listings (make, model, year)'))->toThrow(Exception::class);
    expect(listingIndexes())->toHaveKey('listings_make_model_year_idx')->and(listingIndexes()['listings_make_model_year_idx'])->toBeFalse();

    $migration->up();
    $migration->up(); // and a second time: nothing is rebuilt, nothing fails

    $indexes = listingIndexes();
    foreach (NEW_INDEXES as $name) {
        expect($indexes)->toHaveKey($name)->and($indexes[$name])->toBeTrue();
    }
    expect(DB::selectOne("SELECT indexdef FROM pg_indexes WHERE indexname = 'listings_make_model_year_idx'")->indexdef)->not->toContain('UNIQUE');
});

it('makes the index of the body type, fuel type and transmission partial on active listings too', function () {
    $definition = DB::selectOne("SELECT indexdef FROM pg_indexes WHERE indexname = 'listings_active_spec_idx'")->indexdef;

    expect($definition)->toContain('(body_type, fuel_type, transmission)')->toContain("status)::text = 'active'");
});
