<?php

use App\Modules\Leads\Locking\LeadLocks;
use App\Modules\Leads\Models\Lead;
use Illuminate\Support\Facades\DB;

// The rule of the lock order is in one class (ADR 0071); these tests look at the SQL it sends. What the locks do between
// processes is in Feature/Concurrency.

/** @return list<string> */
function lockSql(Closure $work): array
{
    DB::enableQueryLog();
    $work();
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    return array_values(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'for update') || str_contains($sql, 'for share')));
}

it('locks the leads in ascending id order, in one statement', function () {
    Lead::factory()->count(3)->create();

    $locks = lockSql(fn () => app(LeadLocks::class)->transaction(fn () => app(LeadLocks::class)->lockNewLeads(fn ($q) => $q->where('listing_id', '>', 0))));

    expect($locks)->toHaveCount(1)->and($locks[0])->toContain('from "leads"')->toContain('order by "id" asc')->toEndWith('for update');
});

it('says skip locked when asked to and puts the limit before the lock', function () {
    Lead::factory()->count(3)->create();

    $locks = lockSql(fn () => app(LeadLocks::class)->transaction(fn () => app(LeadLocks::class)->lockNewLeads(fn ($q) => $q, limit: 2, skipLocked: true)));

    expect($locks)->toHaveCount(1)->and($locks[0])->toContain('order by "id" asc limit 2')->toEndWith('for update skip locked');
});

it('returns the ids of the new leads in ascending order and leaves the others alone', function () {
    $new = Lead::factory()->count(3)->create();
    Lead::factory()->create(['status' => 'sent']);

    $ids = app(LeadLocks::class)->transaction(fn () => app(LeadLocks::class)->lockNewLeads(fn ($q) => $q));

    expect($ids)->toBe($new->pluck('id')->sort()->values()->all());
});

it('locks the listing for update', function () {
    $lead = Lead::factory()->create();

    $locks = lockSql(fn () => app(LeadLocks::class)->transaction(fn () => app(LeadLocks::class)->lockListing($lead->listing_id)));

    expect($locks)->toHaveCount(1)->and($locks[0])->toContain('from "listings"')->toEndWith('for update');
});

it('sets the lock timeout from the configuration for the transaction only', function () {
    config(['leads.lock_timeout_ms' => 1234]);

    $inside = app(LeadLocks::class)->transaction(fn () => DB::selectOne("SELECT current_setting('lock_timeout') AS t")->t);

    expect($inside)->toBe('1234ms');
});
