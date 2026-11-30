<?php

use App\Modules\Listings\Models\Listing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

it('prints one row per query of the list endpoint with the plan, rows, buffers and time', function () {
    Listing::factory()->count(30)->create(['make' => 'Toyota', 'model' => 'Alpha']);

    expect(Artisan::call('db:explain-listings', ['--runs' => 2]))->toBe(0);
    $output = Artisan::output();

    expect($output)->toContain('newest, first page')
        ->toContain('deep cursor page')
        ->toContain('make + model + year range')
        ->toContain('make + model + one year')
        ->toContain('body type + fuel type')
        ->toContain('empty result')
        ->toContain('price range, by price')
        ->toContain('mileage_max, newest')
        ->toContain('make + body type + transmission')
        ->toContain('one dealer')
        ->toContain('one dealer, by price')
        ->toContain('single listing')
        ->toContain('| plan |')
        ->toContain('rows read')
        ->toContain('buffers hit/read');
});

it('does not modify data', function () {
    Listing::factory()->count(5)->create();
    $before = DB::table('listings')->count();

    Artisan::call('db:explain-listings', ['--runs' => 1]);

    expect(DB::table('listings')->count())->toBe($before);
});

it('refuses a run count below 1', function () {
    $this->artisan('db:explain-listings', ['--runs' => 0])->assertFailed();
});

it('refuses to run outside local and testing without --force', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->artisan('db:explain-listings', ['--runs' => 1])->assertFailed();
});
