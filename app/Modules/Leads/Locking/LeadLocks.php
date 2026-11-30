<?php

namespace App\Modules\Leads\Locking;

use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Models\Lead;
use App\Modules\Listings\Models\Listing;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use LogicException;

/**
 * The one place where the lock order of listings and leads lives (ADR 0071, docs/events.md).
 *
 * A transaction that takes more than one of these locks takes them in this global order:
 *
 *   1. the conversation row (only `PendingActionService::confirm`, which takes a shared lock on the listing next);
 *   2. the listing row;
 *   3. lead rows, in ascending id, all of them in one statement (`ORDER BY id ... FOR UPDATE`).
 *
 * Two transactions that lock the same rows in the same order queue up and never wait for each other in a circle. A path that locks
 * a single lead (`NotifyDealer`) takes no listing lock; it only reads the listing, which never waits.
 * A writer takes its locks through `transaction()`, so that a lock it cannot get fails fast (SQLSTATE 55P03). `transaction()` is top-level
 * only: it throws a `LogicException` inside an open transaction, because `SET LOCAL lock_timeout` would outlive the call.
 */
class LeadLocks
{
    private const string LOCK_NOT_AVAILABLE = '55P03';

    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws LeadLocksBusy when a lock was not granted within `leads.lock_timeout_ms`; the transaction is rolled back
     * @throws LogicException when a transaction is already open
     */
    public function transaction(Closure $work): mixed
    {
        // SET LOCAL lasts until the end of the outermost transaction, so inside another one the timeout would leak into the work
        // of its caller, and the conversion to LeadLocksBusy below would fire for locks that are not ours. Top level only.
        if ($this->db->transactionLevel() > 0) {
            throw new LogicException('LeadLocks::transaction() opens the outermost transaction itself: its lock timeout lasts until that one ends.');
        }

        $timeout = config()->integer('leads.lock_timeout_ms');

        try {
            return $this->db->transaction(function () use ($work, $timeout) {
                $this->db->statement("SET LOCAL lock_timeout = {$timeout}");

                return $work();
            });
        } catch (QueryException $e) {
            if ($e->getCode() === self::LOCK_NOT_AVAILABLE) {
                // No previous exception: the message of a QueryException holds the SQL.
                throw new LeadLocksBusy("A lock was not granted within {$timeout} ms; another transaction holds a lead or its listing. Nothing was changed.");
            }

            throw $e;
        }
    }

    /** Position 2 of the order. Null when there is no such listing. */
    public function lockListing(int $listingId): ?Listing
    {
        return Listing::query()->withoutEmbedding()->lockForUpdate()->find($listingId);
    }

    /**
     * Position 3 of the order: locks the new leads the scope selects, ascending by id, in one statement. With `$skipLocked` a lead
     * another transaction holds is passed over instead of waited for. Returns the ids of the leads locked, in ascending order.
     *
     * @param  Closure(Builder<Lead>): mixed  $scope
     * @return list<int>
     */
    public function lockNewLeads(Closure $scope, ?int $limit = null, bool $skipLocked = false): array
    {
        $query = Lead::query()->where('status', LeadStatus::New);
        $scope($query);

        $ids = $query->orderBy('id')
            ->when($limit !== null, fn (Builder $q) => $q->limit((int) $limit))
            ->lock($skipLocked ? 'for update skip locked' : 'for update')
            ->pluck('id')
            ->all();

        return array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, array_values($ids));
    }
}
