<?php

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

// Helpers of the tests that run two processes: forked children with their own connection, signals through files, and a wait for
// "the other process is blocked on a lock" read from pg_stat_activity, so that no test depends on a sleep being long enough.
// Each test file requires it, so a file can be run alone.
// Not safe to run in parallel against one database: waitForLockWaiters() counts any session that waits for a lock in the whole
// database, not only the ones of this test, and the tests truncate the tables they use.

/** @var list<int> $GLOBALS['concurrency_children'] */
$GLOBALS['concurrency_children'] = [];

/** @return non-empty-string A path that does not exist yet; creating the file is the signal. */
function signalPath(): string
{
    $path = tempnam(sys_get_temp_dir(), 'signal');
    unlink($path);

    return $path;
}

function waitForSignal(string $path, float $seconds = 15.0): bool
{
    $until = microtime(true) + $seconds;
    while (! file_exists($path) && microtime(true) < $until) {
        usleep(10_000);
    }

    return file_exists($path);
}

function sendSignal(string $path): void
{
    file_put_contents($path, 'go');
}

/**
 * Runs the work in a forked child with a connection of its own. What the work returns, or the class and SQLSTATE of what it
 * throws, is written to the result file; the child always ends by SIGKILL, so that none of the test framework's shutdown runs in it.
 *
 * @param  Closure(): mixed  $work
 * @return array{pid: int, result: string}
 */
function forkChild(Closure $work): array
{
    $result = signalPath();
    DB::disconnect();
    $pid = pcntl_fork();
    if ($pid === 0) {
        try {
            file_put_contents($result, 'ok:'.json_encode($work()));
        } catch (Throwable $e) {
            file_put_contents($result, 'error:'.$e::class.':'.(string) $e->getCode().':'.$e->getMessage());
        } finally {
            posix_kill(posix_getpid(), SIGKILL);
        }
    }
    $GLOBALS['concurrency_children'][] = $pid;

    return ['pid' => $pid, 'result' => $result];
}

/** The result a child wrote, once it has ended. @param array{pid: int, result: string} $child */
function childResult(array $child): string
{
    pcntl_waitpid($child['pid'], $status);
    $result = file_exists($child['result']) ? (string) file_get_contents($child['result']) : 'no result';
    @unlink($child['result']);

    return $result;
}

/** Waits until this many other backends of the database wait for a lock; false when they did not within the time. */
function waitForLockWaiters(int $count = 1, float $seconds = 15.0): bool
{
    $until = microtime(true) + $seconds;
    do {
        $waiting = (int) DB::scalar("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock' AND pid <> pg_backend_pid()");
        if ($waiting >= $count) {
            return true;
        }
        usleep(10_000);
    } while (microtime(true) < $until);

    return false;
}

/** Kills what a failed test left running and waits for it; used in beforeEach and afterEach. */
function reapChildren(): void
{
    foreach ($GLOBALS['concurrency_children'] as $pid) {
        posix_kill($pid, SIGKILL);
        pcntl_waitpid($pid, $status);
    }
    $GLOBALS['concurrency_children'] = [];
}

/** A second connection in this process, for a test to hold a lock on while the code under test runs on the default one. */
function holderConnection(): Connection
{
    config(['database.connections.holder' => config('database.connections.'.config('database.default'))]);
    DB::purge('holder');

    return DB::connection('holder');
}

function releaseHolder(): void
{
    $holder = DB::connection('holder');
    while ($holder->transactionLevel() > 0) {
        $holder->rollBack();
    }
    DB::purge('holder');
}

/** @return list<int> ids of leads on one listing, inserted in bulk, `new`, and as old as the given number of days */
function bulkLeads(int $listingId, int $count, int $daysOld = 40): array
{
    $rows = [];
    $stamp = now()->subDays($daysOld);
    for ($i = 0; $i < $count; $i++) {
        $rows[] = ['listing_id' => $listingId, 'contact_name' => 'Jane Buyer', 'email' => "jane{$i}@buyer.example", 'status' => 'new', 'created_at' => $stamp, 'updated_at' => $stamp];
    }
    DB::table('leads')->insert($rows);

    return DB::table('leads')->where('listing_id', $listingId)->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
}
