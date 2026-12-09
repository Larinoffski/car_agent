<?php

namespace App\Shared\Events;

use Exception;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Wire\AMQPTable;

/**
 * Moves messages from the dead-letter queue back to the work queue (ADR 0069), each with a fresh delivery history: the
 * broker's x-death trail and our x-failure note are dropped, so the message gets its full set of deliveries again.
 * A message is acked in the dead-letter queue only after the broker confirmed the copy, so a crash leaves it in both
 * queues, never in neither; the consumer is idempotent by event id, so the second copy does no harm.
 * It reads at most the number of messages the queue held when it started: a message that fails again and returns is not read twice in one run.
 */
final class DlqReplayer
{
    public function __construct(
        private readonly AMQPChannel $channel,
        private readonly RabbitMqTopology $topology,
        private readonly QueuePublisher $publisher,
    ) {}

    /**
     * @return int How many messages were moved.
     *
     * @throws DlqReplayInterrupted when a republish fails: the messages moved so far stay moved, the failed one stays in the queue.
     */
    public function replay(?int $limit): int
    {
        // Passive: fails loudly when the queue does not exist (run events:declare-topology) instead of creating it.
        /** @var array{0: string, 1: int, 2: int}|null $declared */
        $declared = $this->channel->queue_declare($this->topology->deadLetterQueue(), true);
        $waiting = $declared[1] ?? 0;
        $max = $limit === null ? $waiting : min($limit, $waiting);

        $moved = 0;
        while ($moved < $max && ($message = $this->channel->basic_get($this->topology->deadLetterQueue(), false)) !== null) {
            /** @var array<string, mixed> $properties */
            $properties = $message->get_properties();
            try {
                $this->publisher->publish($this->topology->workQueue(), $message->getBody(), $this->freshProperties($properties));
            } catch (Exception $e) {
                // The message stays unacked in the dead-letter queue (it returns there when the channel closes); the rest is not tried.
                throw new DlqReplayInterrupted($moved, $e);
            }
            $this->channel->basic_ack($message->getDeliveryTag());
            $moved++;
        }

        return $moved;
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    private function freshProperties(array $properties): array
    {
        $headers = $properties['application_headers'] ?? null;
        unset($properties['application_headers']);
        if ($headers instanceof AMQPTable) {
            // Every x- header is the broker's or ours (x-death, x-first-death-*, x-failure).
            $kept = array_filter($headers->getNativeData(), static fn (string|int $key): bool => ! str_starts_with((string) $key, 'x-'), ARRAY_FILTER_USE_KEY);
            if ($kept !== []) {
                $properties['application_headers'] = new AMQPTable($kept);
            }
        }

        return $properties;
    }
}
