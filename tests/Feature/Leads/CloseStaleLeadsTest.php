<?php

use App\Modules\Leads\Actions\CloseStaleLeads;
use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Models\Lead;
use Illuminate\Support\Facades\DB;

// LeadLocks::transaction() is top-level only, as in production: end the transaction RefreshDatabase opened around the test and
// clean up by truncating, as tests/Feature/Concurrency does.
beforeEach(fn () => DB::rollBack());
afterEach(fn () => DB::statement('TRUNCATE leads, listings, dealers RESTART IDENTITY CASCADE'));

it('closes the new leads older than the cutoff and nothing else', function () {
    $stale = Lead::factory()->create(['created_at' => now()->subDays(40)]);
    $fresh = Lead::factory()->create(['created_at' => now()->subDays(5)]);
    $sent = Lead::factory()->create(['created_at' => now()->subDays(40), 'status' => LeadStatus::Sent]);

    $closed = app(CloseStaleLeads::class)->handle(30);

    expect($closed)->toBe(1)
        ->and($stale->fresh()?->status)->toBe(LeadStatus::Closed)
        ->and($fresh->fresh()?->status)->toBe(LeadStatus::New)
        ->and($sent->fresh()?->status)->toBe(LeadStatus::Sent);
});

it('works through the leads in batches', function () {
    config(['leads.close_batch' => 2]);
    $leads = Lead::factory()->count(5)->create(['created_at' => now()->subDays(40)]);

    $closed = app(CloseStaleLeads::class)->handle(30);

    expect($closed)->toBe(5)
        ->and(Lead::query()->whereIn('id', $leads->pluck('id'))->where('status', LeadStatus::Closed)->count())->toBe(5);
});

it('takes the number of days from the configuration unless the command is given one', function () {
    config(['leads.stale_days' => 10]);
    $a = Lead::factory()->create(['created_at' => now()->subDays(12)]);
    $b = Lead::factory()->create(['created_at' => now()->subDays(20)]);

    $this->artisan('leads:close-stale')->expectsOutputToContain('Closed 2 stale lead')->assertSuccessful();
    expect($a->fresh()?->status)->toBe(LeadStatus::Closed);

    $c = Lead::factory()->create(['created_at' => now()->subDays(12)]);
    $this->artisan('leads:close-stale', ['--days' => 15])->expectsOutputToContain('Closed 0 stale lead')->assertSuccessful();
    expect($c->fresh()?->status)->toBe(LeadStatus::New)->and($b->fresh()?->status)->toBe(LeadStatus::Closed);
});

it('refuses a number of days that is not a positive integer', function () {
    $this->artisan('leads:close-stale', ['--days' => '0'])->assertFailed();
    $this->artisan('leads:close-stale', ['--days' => 'x'])->assertFailed();
});
