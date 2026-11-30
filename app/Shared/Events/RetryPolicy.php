<?php

namespace App\Shared\Events;

use InvalidArgumentException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

/**
 * How many times a message may be delivered before it goes to the dead-letter queue (ADR 0069). The count is kept by
 * the broker: every time the work queue dead-letters a rejected message, RabbitMQ adds one to the `count` of the
 * `x-death` entry for that queue and the reason `rejected`. The consumer sleeps nowhere; the retry queue holds the message for its ttl.
 */
final readonly class RetryPolicy
{
    public function __construct(private int $maxDeliveries, private string $workQueue)
    {
        if ($maxDeliveries < 1) {
            throw new InvalidArgumentException('A message must be delivered at least once.');
        }
    }

    /** The number of this delivery: 1 for a message that was never rejected from the work queue. */
    public function deliveryNumber(AMQPMessage $message): int
    {
        $headers = $message->has('application_headers') ? $message->get('application_headers') : null;
        $deaths = $headers instanceof AMQPTable ? ($headers->getNativeData()['x-death'] ?? []) : [];

        $rejected = 0;
        if (is_array($deaths)) {
            foreach ($deaths as $death) {
                if (is_array($death) && ($death['queue'] ?? null) === $this->workQueue && ($death['reason'] ?? null) === 'rejected') {
                    $rejected += is_int($death['count'] ?? null) ? $death['count'] : 0;
                }
            }
        }

        return $rejected + 1;
    }

    /** Whether a message whose delivery number $delivery failed may be delivered again. */
    public function shouldRetry(int $delivery): bool
    {
        return $delivery < $this->maxDeliveries;
    }
}
