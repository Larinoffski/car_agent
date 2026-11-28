<?php

use App\Modules\Listings\Models\Listing;
use Illuminate\Support\Facades\DB;

function snapshot(): array
{
    return [
        DB::table('dealers')->orderBy('id')->get()->toArray(),
        DB::table('listings')->orderBy('id')->get()->toArray(),
    ];
}

it('seeds the requested number of dealers and listings', function () {
    $this->artisan('listings:seed', ['--count' => 50, '--dealers' => 4, '--seed' => 1])->assertSuccessful();

    expect(DB::table('dealers')->count())->toBe(4)
        ->and(DB::table('listings')->count())->toBe(50)
        ->and(Listing::query()->where('status', 'sold')->count())->toBeLessThan(50);
});

it('gives the same data for the same seed and replaces earlier data', function () {
    $this->artisan('listings:seed', ['--count' => 60, '--dealers' => 5, '--seed' => 9])->assertSuccessful();
    $first = snapshot();

    $this->artisan('listings:seed', ['--count' => 60, '--dealers' => 5, '--seed' => 9])->assertSuccessful();

    expect(snapshot())->toEqual($first)
        ->and(DB::table('listings')->count())->toBe(60);

    $this->artisan('listings:seed', ['--count' => 60, '--dealers' => 5, '--seed' => 10])->assertSuccessful();

    expect(snapshot())->not->toEqual($first);
});

it('inserts in chunks without changing the data', function () {
    $this->artisan('listings:seed', ['--count' => 50, '--dealers' => 4, '--seed' => 2, '--chunk' => 1000])->assertSuccessful();
    $whole = snapshot();

    DB::enableQueryLog();
    $this->artisan('listings:seed', ['--count' => 50, '--dealers' => 4, '--seed' => 2, '--chunk' => 7])->assertSuccessful();
    $inserts = collect(DB::getQueryLog())->filter(fn (array $q) => str_starts_with($q['query'], 'insert into "listings"'))->count();

    expect($inserts)->toBe(8)
        ->and(snapshot())->toEqual($whole);
});

it('rejects a count or a dealer number below one', function () {
    $this->artisan('listings:seed', ['--count' => 0])->assertFailed();
    $this->artisan('listings:seed', ['--dealers' => 0])->assertFailed();
});
