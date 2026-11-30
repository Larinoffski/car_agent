<?php

namespace App\Shared\Outbox;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The write side of the transactional outbox (ADR 0068). An event is a row written in the transaction of the change
 * that caused it: both commit or neither does, so there is never a change without its event or an event without its
 * change. `outbox:relay` publishes the rows afterwards.
 */
class Outbox
{
    /**
     * @param  array<string, mixed>  $payload  Identifiers only: a consumer reads what it needs from the database.
     * @return string The event id.
     *
     * @throws LogicException when called outside a transaction, where the guarantee would not hold.
     */
    public function record(string $name, array $payload): string
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('An outbox event must be recorded in the transaction of the change that caused it.');
        }

        $eventId = Str::uuid()->toString();
        // The clock of the application, not the column default: the relay compares with it, and a default rounds to the
        // second, which can put a new event up to half a second in the future.
        $now = now();
        DB::table('outbox_events')->insert([
            'event_id' => $eventId,
            'name' => $name,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'occurred_at' => $now,
            'next_attempt_at' => $now,
        ]);

        return $eventId;
    }
}
