<?php

use App\Modules\Leads\Actions\CloseStaleLeads;
use App\Modules\Leads\Actions\MarkListingSold;
use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Locking\LeadLocksBusy;
use App\Modules\Listings\Models\Listing;
use Illuminate\Support\Facades\DB;

// A lead another transaction holds, simulated by a second connection of this process (holderConnection): no fork is needed
// because the code under test runs on the default connection and the holder never waits.

require_once __DIR__.'/ConcurrencyHelpers.php';

beforeEach(function () {
    $this->artisan('migrate')->assertSuccessful();
    DB::statement('TRUNCATE leads, listings, dealers RESTART IDENTITY CASCADE');
});

afterEach(function () {
    releaseHolder();
    DB::statement('TRUNCATE leads, listings, dealers RESTART IDENTITY CASCADE');
});

it('makes listings:mark-sold fail fast with a clear error when a lead stays locked, and changes nothing', function () {
    config(['leads.lock_timeout_ms' => 300]);
    $listing = Listing::factory()->create();
    $ids = bulkLeads($listing->id, 3);
    $holder = holderConnection();
    $holder->beginTransaction();
    $holder->select('SELECT id FROM leads WHERE id = ? FOR UPDATE', [$ids[1]]);

    $started = microtime(true);
    $failure = null;
    try {
        app(MarkListingSold::class)->handle($listing->id);
    } catch (LeadLocksBusy $e) {
        $failure = $e;
    }
    $waited = microtime(true) - $started;

    expect($failure)->toBeInstanceOf(LeadLocksBusy::class)
        ->and($failure?->getMessage())->toContain('300 ms')->not->toContain('select')->and($failure?->getPrevious())->toBeNull()
        ->and($waited)->toBeGreaterThan(0.25)->toBeLessThan(5.0)
        ->and(DB::table('listings')->where('id', $listing->id)->value('status'))->toBe('active')
        ->and(DB::table('leads')->where('status', LeadStatus::New->value)->count())->toBe(3);
});

it('reports the same on the command line and exits non-zero', function () {
    config(['leads.lock_timeout_ms' => 200]);
    $listing = Listing::factory()->create();
    $ids = bulkLeads($listing->id, 1);
    $holder = holderConnection();
    $holder->beginTransaction();
    $holder->select('SELECT id FROM leads WHERE id = ? FOR UPDATE', [$ids[0]]);

    $this->artisan('listings:mark-sold', ['id' => $listing->id])->expectsOutputToContain('200 ms')->assertFailed();
});

it('lets leads:close-stale skip a locked lead, close the rest, and close the skipped one on the next run', function () {
    $listing = Listing::factory()->create();
    $ids = bulkLeads($listing->id, 4);
    $holder = holderConnection();
    $holder->beginTransaction();
    $holder->select('SELECT id FROM leads WHERE id = ? FOR UPDATE', [$ids[2]]);

    $closed = app(CloseStaleLeads::class)->handle(30);

    expect($closed)->toBe(3)
        ->and(DB::table('leads')->where('status', LeadStatus::New->value)->pluck('id')->all())->toBe([$ids[2]]);

    releaseHolder();

    expect(app(CloseStaleLeads::class)->handle(30))->toBe(1)
        ->and(DB::table('leads')->where('status', LeadStatus::New->value)->count())->toBe(0);
});
