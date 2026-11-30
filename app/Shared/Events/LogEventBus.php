<?php

namespace App\Shared\Events;

use App\Shared\StandIn;
use Psr\Log\LoggerInterface;

final class LogEventBus implements EventBus, StandIn
{
    public function __construct(private readonly LoggerInterface $logger) {}

    public function publish(string $name, string $eventId, array $payload): void
    {
        $this->logger->info('Domain event published', [
            'event' => $name,
            'event_id' => $eventId,
            'payload' => $payload,
        ]);
    }
}
