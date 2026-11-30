<?php

use App\Modules\Leads\Actions\CloseStaleLeads;
use App\Modules\Leads\Actions\MarkListingSold;
use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Locking\LeadLocks;
use App\Modules\Listings\Enums\ListingStatus;
use App\Modules\Listings\Models\Listing;
use Illuminate\Support\Facades\DB;

// The lock order of ADR 0071 under load: writers that lock the same leads at the same moment, many rounds, no deadlock.
// A round starts its children together: the parent holds an advisory lock that each child asks for first.

require_once __DIR__.'/ConcurrencyHelpers.php';

const ROUNDS = 15;
const LEADS = 200;
const BARRIER = 7101;

beforeEach(function () {
    reapChildren();
    $this->artisan('migrate')->assertSuccessful();
    DB::statement('TRUNCATE leads, listings, dealers RESTART IDENTITY CASCADE');
});

afterEach(function () {
    reapChildren();
    releaseHolder();
    DB::statement('TRUNCATE leads, listings, dealers RESTART IDENTITY CASCADE');
});

/**
 * Runs the works as children that start at the same moment and returns what each wrote.
 *
 * @param  list<Closure(): mixed>  $works
 * @return list<string>
 */
function runTogether(array $works): array
{
    $holder = holderConnection();
    $holder->select('SELECT pg_advisory_lock(?)', [BARRIER]);
    $children = array_map(fn (Closure $work) => forkChild(function () use ($work) {
        DB::select('SELECT pg_advisory_lock(?)', [BARRIER]);
        DB::select('SELECT pg_advisory_unlock(?)', [BARRIER]);

        return $work();
    }), $works);
    expect(waitForLockWaiters(count($works)))->toBeTrue('the children did not all reach the barrier');
    $holder->select('SELECT pg_advisory_unlock(?)', [BARRIER]);
    releaseHolder();

    return array_map(childResult(...), $children);
}

it('never deadlocks when writers lock overlapping sets of the same leads at the same time, rounds on end', function () {
    $listing = Listing::factory()->create();
    $ids = bulkLeads($listing->id, LEADS);
    $firstHalf = $ids[(int) (LEADS * 0.75)];  // sets of 75% of the leads, from each end: they overlap in the middle half
    $secondHalf = $ids[(int) (LEADS * 0.25)];

    for ($round = 1; $round <= ROUNDS; $round++) {
        $results = runTogether([
            fn () => app(LeadLocks::class)->transaction(fn () => count(app(LeadLocks::class)->lockNewLeads(fn ($q) => $q->where('id', '<=', $firstHalf)))),
            fn () => app(LeadLocks::class)->transaction(fn () => count(app(LeadLocks::class)->lockNewLeads(fn ($q) => $q->where('id', '>=', $secondHalf)))),
        ]);

        foreach ($results as $result) {
            expect($result)->toStartWith('ok:', "round {$round}: {$result}");
        }
    }
});

it('never deadlocks when listings:mark-sold and leads:close-stale run over the same leads at the same time, and closes each lead once', function () {
    $listing = Listing::factory()->create();
    bulkLeads($listing->id, LEADS);

    for ($round = 1; $round <= ROUNDS; $round++) {
        DB::table('leads')->update(['status' => LeadStatus::New->value]);
        DB::table('listings')->update(['status' => ListingStatus::Active->value]);

        $results = runTogether([
            fn () => app(MarkListingSold::class)->handle($listing->id),
            fn () => app(CloseStaleLeads::class)->handle(30),
        ]);

        $closed = 0;
        foreach ($results as $result) {
            expect($result)->toStartWith('ok:', "round {$round}: {$result}");
            $closed += (int) substr($result, 3);
        }
        expect($closed)->toBe(LEADS, "round {$round}: every lead is closed by exactly one of the two")
            ->and(DB::table('leads')->where('status', '!=', LeadStatus::Closed->value)->count())->toBe(0)
            ->and(DB::table('listings')->where('id', $listing->id)->value('status'))->toBe('sold');
    }
});

it('serialises two runs of listings:mark-sold on one listing: the second finds nothing left to close', function () {
    $listing = Listing::factory()->create();
    bulkLeads($listing->id, LEADS);

    $results = runTogether([
        fn () => app(MarkListingSold::class)->handle($listing->id),
        fn () => app(MarkListingSold::class)->handle($listing->id),
    ]);

    sort($results);
    expect($results)->toBe(['ok:0', 'ok:'.LEADS]);
});
