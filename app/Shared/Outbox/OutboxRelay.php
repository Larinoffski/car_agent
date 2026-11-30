<?php

namespace App\Shared\Outbox;

use App\Shared\Events\EventBus;
use App\Shared\Events\EventBusUnavailable;
use App\Shared\Events\FailureText;
use Exception;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Context;
use Psr\Log\LoggerInterface;

/**
 * Publishes the due, unpublished rows of `outbox_events` through the EventBus contract (ADR 0068).
 *
 * One transaction per event: the row is taken with FOR UPDATE SKIP LOCKED, published, marked, and committed. Only that
 * one row is locked, for as long as the publish takes (bounded by the connect, declaration and confirm timeouts of the bus together, see ADR 0068), and relays that run
 * side by side take different rows. A claim-then-publish scheme with a lease column would free the row during the
 * publish, but would need a lease timeout and a reaper; this needs neither.
 *
 * An event that fails `outbox.max_attempts` times for reasons of its own is parked (`failed_at`): the relay no longer
 * scans it and logs it once at error level; `outbox:retry-failed` re-arms it.
 *
 * Delivery is at-least-once. A crash between the publish and the commit leaves the row unpublished, so the next run
 * publishes the same event id again; consumers deduplicate by it. Order is per event, not global: a failed event waits
 * for its backoff while later ones go ahead, and two relays publish concurrently. A consumer must not rely on
 * the order of different events; it reads the current state from the database (ADR 0069).
 */
class OutboxRelay
{
    private const string PUBLISHED = 'published';

    private const string FAILED = 'failed';

    private const string BUS_DOWN = 'bus_down';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly EventBus $bus,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Handles up to $limit due events. A failing event is rescheduled and the run goes on with the next one, so one
     * event that can never be published does not hold back the others. The run stops only at a failure of the bus
     * itself (EventBusUnavailable: unreachable, closed, no confirm in time): every other event would fail the same way
     * and wait for its timeout too. The rule is by exception type; everything else (a nack, an unroutable event, a
     * payload that cannot be decoded) belongs to the event.
     *
     * @return array{published: int, failed: int} Parked events count as failed.
     */
    public function relay(int $limit): array
    {
        $published = 0;
        $failed = 0;
        while ($published + $failed < $limit) {
            // A long-lived relay: the log context of one event must not reach the next (ADR 0073).
            Context::flush();
            $outcome = $this->next();
            if ($outcome === null) {
                break;
            }
            if ($outcome === self::PUBLISHED) {
                $published++;

                continue;
            }
            $failed++;
            if ($outcome === self::BUS_DOWN) {
                break;
            }
        }

        return ['published' => $published, 'failed' => $failed];
    }

    /** @return self::*|null Null: nothing is due. */
    private function next(): ?string
    {
        /** @var self::PUBLISHED|self::FAILED|self::BUS_DOWN|null $outcome */
        $outcome = $this->db->transaction(function (): ?string {
            /** @var object{id: int, event_id: string, name: string, payload: string, attempts: int}|null $row */
            $row = $this->db->table('outbox_events')
                ->whereNull('published_at')
                ->whereNull('failed_at')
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
                $busDown = $e instanceof EventBusUnavailable;
                // A failure of the bus is not the event's fault and never parks it: the event is published when the bus is back.
                $park = ! $busDown && $attempts >= config()->integer('outbox.max_attempts');
                $this->db->table('outbox_events')->where('id', $row->id)->update([
                    'attempts' => $attempts,
                    'last_error' => FailureText::of($e),
                    'next_attempt_at' => now()->addSeconds($this->backoff($attempts)),
                    'failed_at' => $park ? now() : null,
                ]);
                $context = ['event_id' => $row->event_id, 'attempts' => $attempts, 'error' => FailureText::of($e)];
                if ($park) {
                    $this->logger->error('Outbox event parked after too many failed publishes; outbox:retry-failed re-arms it', $context);
                } else {
                    $this->logger->warning('Outbox event could not be published', $context);
                }

                return $busDown ? self::BUS_DOWN : self::FAILED;
            }

            $this->db->table('outbox_events')->where('id', $row->id)->update(['published_at' => now(), 'last_error' => null]);

            return self::PUBLISHED;
        });

        return $outcome;
    }

    private function backoff(int $attempts): int
    {
        $max = config()->integer('outbox.backoff_max_seconds');

        // The exponent is capped: 2^62 would overflow an int on a long outage.
        return min($max, config()->integer('outbox.backoff_base_seconds') * (int) (2 ** min($attempts - 1, 20)));
    }
}
