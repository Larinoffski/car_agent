<?php

namespace App\Shared\Outbox;

use App\Shared\Events\EventBus;
use App\Shared\Events\FailureText;
use Exception;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

/**
 * Publishes the due, unpublished rows of `outbox_events` through the EventBus contract (ADR 0068).
 *
 * One transaction per event: the row is taken with FOR UPDATE SKIP LOCKED, published, marked, and committed. Only that
 * one row is locked, for as long as the publish takes (bounded by the confirm timeout of the bus), and relays that run
 * side by side take different rows. A claim-then-publish scheme with a lease column would free the row during the
 * publish, but would need a lease timeout and a reaper; this needs neither.
 *
 * Delivery is at-least-once. A crash between the publish and the commit leaves the row unpublished, so the next run
 * publishes the same event id again; consumers deduplicate by it. Order is per event, not global: a failed event waits
 * for its backoff while later ones go ahead, and two relays publish concurrently. A consumer must not rely on
 * the order of different events; it reads the current state from the database (ADR 0069).
 */
class OutboxRelay
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly EventBus $bus,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Publishes up to $limit events, and stops at the first failure: a failure usually means the broker is down, and
     * every further event would wait for its timeout too.
     *
     * @return array{published: int, failed: int}
     */
    public function relay(int $limit): array
    {
        $published = 0;
        while ($published < $limit) {
            $outcome = $this->next();
            if ($outcome === null) {
                break;
            }
            if ($outcome === false) {
                return ['published' => $published, 'failed' => 1];
            }
            $published++;
        }

        return ['published' => $published, 'failed' => 0];
    }

    /** @return bool|null True: published. False: failed and rescheduled. Null: nothing is due. */
    private function next(): ?bool
    {
        /** @var bool|null $outcome */
        $outcome = $this->db->transaction(function (): ?bool {
            /** @var object{id: int, event_id: string, name: string, payload: string, attempts: int}|null $row */
            $row = $this->db->table('outbox_events')
                ->whereNull('published_at')
                ->where('next_attempt_at', '<=', now())
                ->orderBy('id')
                ->lock('for update skip locked')
                ->first();
            if ($row === null) {
                return null;
            }

            try {
                /** @var array<string, mixed> $payload */
                $payload = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
                $this->bus->publish($row->name, $row->event_id, $payload);
            } catch (Exception $e) {
                $attempts = $row->attempts + 1;
                $this->db->table('outbox_events')->where('id', $row->id)->update([
                    'attempts' => $attempts,
                    'last_error' => FailureText::of($e),
                    'next_attempt_at' => now()->addSeconds($this->backoff($attempts)),
                ]);
                $this->logger->warning('Outbox event could not be published', [
                    'event_id' => $row->event_id, 'attempts' => $attempts, 'error' => FailureText::of($e),
                ]);

                return false;
            }

            $this->db->table('outbox_events')->where('id', $row->id)->update(['published_at' => now(), 'last_error' => null]);

            return true;
        });

        return $outcome;
    }

    private function backoff(int $attempts): int
    {
        $max = config()->integer('outbox.backoff_max_seconds');

        // The exponent is capped: 2^62 would overflow an int on a long outage.
        return min($max, config()->integer('outbox.backoff_base_seconds') * (2 ** min($attempts - 1, 20)));
    }
}
