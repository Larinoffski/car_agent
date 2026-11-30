<?php

use App\Modules\Leads\Actions\MarkListingSold;
use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Models\Lead;
use App\Modules\Listings\Enums\ListingStatus;
use App\Modules\Listings\Models\Listing;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

// LeadLocks::transaction() is top-level only, as in production: end the transaction RefreshDatabase opened around the test and
// clean up by truncating, as tests/Feature/Concurrency does.
beforeEach(fn () => DB::rollBack());
afterEach(fn () => DB::statement('TRUNCATE leads, listings, dealers RESTART IDENTITY CASCADE'));

it('marks the listing sold and closes its new leads', function () {
    $listing = Listing::factory()->create();
    $leads = Lead::factory()->count(3)->create(['listing_id' => $listing->id]);

    $closed = app(MarkListingSold::class)->handle($listing->id);

    expect($closed)->toBe(3)
        ->and($listing->fresh()?->status)->toBe(ListingStatus::Sold)
        ->and(Lead::query()->whereIn('id', $leads->pluck('id'))->pluck('status')->unique()->all())->toBe([LeadStatus::Closed]);
});

it('leaves a lead that was already sent, and the leads of other listings, alone', function () {
    $listing = Listing::factory()->create();
    $sent = Lead::factory()->create(['listing_id' => $listing->id, 'status' => LeadStatus::Sent]);
    $other = Lead::factory()->create();

    app(MarkListingSold::class)->handle($listing->id);

    expect($sent->fresh()?->status)->toBe(LeadStatus::Sent)
        ->and($other->fresh()?->status)->toBe(LeadStatus::New)
        ->and($other->listing->fresh()?->status)->toBe(ListingStatus::Active);
});

it('closes the leftover new leads of a listing that is already sold, so it can be run again', function () {
    $listing = Listing::factory()->sold()->create();
    $lead = Lead::factory()->create(['listing_id' => $listing->id]);

    $closed = app(MarkListingSold::class)->handle($listing->id);

    expect($closed)->toBe(1)->and($lead->fresh()?->status)->toBe(LeadStatus::Closed)
        ->and(app(MarkListingSold::class)->handle($listing->id))->toBe(0);
});

it('fails for a listing that does not exist', function () {
    app(MarkListingSold::class)->handle(999999);
})->throws(ModelNotFoundException::class);

it('has a command that reports how many leads it closed', function () {
    $listing = Listing::factory()->create();
    Lead::factory()->count(2)->create(['listing_id' => $listing->id]);

    $this->artisan('listings:mark-sold', ['id' => $listing->id])->expectsOutputToContain('closed 2 new lead')->assertSuccessful();
});

it('has a command that fails for a missing listing and for an id that is not a positive integer', function () {
    $this->artisan('listings:mark-sold', ['id' => '999999'])->expectsOutputToContain('not found')->assertFailed();
    $this->artisan('listings:mark-sold', ['id' => 'abc'])->assertFailed();
    $this->artisan('listings:mark-sold', ['id' => '0'])->assertFailed();
});
