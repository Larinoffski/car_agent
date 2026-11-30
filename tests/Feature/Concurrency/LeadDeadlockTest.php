<?php

use App\Modules\Leads\Models\Lead;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

// The hazard that the lock order of ADR 0071 removes: two transactions that lock the same two leads in opposite order.
// Two processes, committed rows, cleanup by hand, as in ConfirmLockTest.

require_once __DIR__.'/ConcurrencyHelpers.php';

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

it('reports 40P01 deadlock_detected to one of two transactions that lock two leads in opposite order', function () {
    [$first, $second] = Lead::factory()->count(2)->create()->pluck('id')->all();
    $lock = fn (ConnectionInterface $connection, int $id) => $connection->select('SELECT id FROM leads WHERE id = ? FOR UPDATE', [$id]);

    // The parent holds the second lead on a connection of its own (a fork must not share a connection that is in a transaction);
    // the child takes the first, then asks for the second and waits for the parent.
    $holder = holderConnection();
    $holder->beginTransaction();
    $lock($holder, $second);
    $child = forkChild(function () use ($first, $second, $lock) {
        DB::transaction(function () use ($first, $second, $lock) {
            $lock(DB::connection(), $first);
            $lock(DB::connection(), $second);
        });

        return 'finished';
    });
    expect(waitForLockWaiters())->toBeTrue('the child never waited for the lock on the second lead');

    // Now the parent asks for the first lead: a circle. PostgreSQL ends one of the two after deadlock_timeout.
    $parentDeadlocked = false;
    try {
        $lock($holder, $first);
    } catch (QueryException $e) {
        $parentDeadlocked = $e->getCode() === '40P01';
        expect($parentDeadlocked)->toBeTrue('the parent failed, but not with 40P01: '.$e->getCode());
    }
    $holder->rollBack();
    $result = childResult($child);

    $childDeadlocked = str_contains($result, ':40P01:');
    expect($parentDeadlocked xor $childDeadlocked)->toBeTrue("exactly one transaction must be the victim; the child said: {$result}");
    if (! $childDeadlocked) {
        expect($result)->toBe('ok:"finished"');
    }
});
