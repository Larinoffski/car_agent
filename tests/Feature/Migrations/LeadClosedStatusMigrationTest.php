<?php

use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Models\Lead;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Like ListingIndexesMigrationTest: the migration is called directly and the tables are emptied by hand.

function leadStatusMigration(): Migration
{
    $migration = require base_path('database/migrations/2026_11_29_160000_add_closed_to_leads_status.php');
    assert($migration instanceof Migration);

    return $migration;
}

function leadStatusConstraint(): object
{
    return DB::selectOne("SELECT pg_get_constraintdef(oid) AS definition, convalidated FROM pg_constraint WHERE conrelid = 'leads'::regclass AND conname = 'leads_status_check'");
}

beforeEach(function () {
    $this->artisan('migrate')->assertSuccessful();
    DB::statement('TRUNCATE leads, listings, dealers RESTART IDENTITY CASCADE');
});

afterEach(function () {
    DB::statement('TRUNCATE leads, listings, dealers RESTART IDENTITY CASCADE');
    leadStatusMigration()->up();
});

it('has the closed case', function () {
    expect(LeadStatus::Closed->value)->toBe('closed');
});

it('lets the check constraint accept closed and refuse anything else, and leaves it validated', function () {
    $lead = Lead::factory()->create(['status' => LeadStatus::Closed]);

    expect($lead->fresh()?->status)->toBe(LeadStatus::Closed)
        ->and(fn () => DB::table('leads')->where('id', $lead->id)->update(['status' => 'bogus']))->toThrow(Exception::class)
        ->and(leadStatusConstraint()->convalidated)->toBeTrue();
});

it('adds the constraint without scanning the table under the exclusive lock: not valid first, validated after', function () {
    expect(leadStatusMigration()->withinTransaction)->toBeFalse();
});

it('can run twice', function () {
    leadStatusMigration()->up();
    leadStatusMigration()->up();

    expect(leadStatusConstraint()->definition)->toContain('closed')->and(leadStatusConstraint()->convalidated)->toBeTrue();
});

it('goes down by reopening the closed leads, which closing only ever took from new, and restoring the old constraint', function () {
    $lead = Lead::factory()->create(['status' => LeadStatus::Closed]);

    leadStatusMigration()->down();

    expect(DB::table('leads')->where('id', $lead->id)->value('status'))->toBe('new')
        ->and(leadStatusConstraint()->definition)->not->toContain('closed');

    leadStatusMigration()->up();
    expect(leadStatusConstraint()->definition)->toContain('closed');
});
