<?php

namespace App\Shared\Events;

interface EventBus
{
    /**
     * @param  string  $eventId  Unique per event; consumers use it to deduplicate.
     * @param  array<string, mixed>  $payload
     */
    public function publish(string $name, string $eventId, array $payload): void;
}
