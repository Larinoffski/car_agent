<?php

namespace App\Shared\Events;

use Closure;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Takes the messages of the work queue one at a time and settles each one (ADR 0069):
 *
 * - the handler returned: ack, after its transaction committed (the handler owns the transaction);
 * - PoisonMessage, or a body that is no event: copy to the dead-letter queue, then ack;
 * - any other failure: reject without requeue, and the broker dead-letters the message to the retry queue, which
 *   returns it after its ttl; once the delivery number reaches the limit the message goes to the dead-letter queue instead.
 *
 * Copying to the dead-letter queue before the ack can leave a copy and a redelivery if the process dies in between:
 * the handler is idempotent by event id, so the duplicate does no harm. If the copy fails nothing is acked and the
 * exception ends the run: the message is not lost.
 */
final class QueueConsumer
{
    private bool $stopped = false;

    private int $handled = 0;

    /** @param  Closure(EventEnvelope): void  $handler */
    public function __construct(
        private readonly AMQPChannel $channel,
        private readonly RabbitMqTopology $topology,
        private readonly int $prefetch,
        private readonly RetryPolicy $policy,
        private readonly QueuePublisher $deadLetters,
        private readonly Closure $handler,
        private readonly LoggerInterface $logger,
        private readonly float $waitSeconds,
    ) {}

    /** Consumes until stop() is called or $maxMessages messages were handled; returns how many were. */
    public function run(?int $maxMessages): int
    {
        // At most $prefetch unacknowledged messages are held by this consumer; the broker sends no more until they are settled.
        $this->channel->basic_qos(0, $this->prefetch, false);
        $tag = $this->channel->basic_consume($this->topology->workQueue(), '', false, false, false, false, function (AMQPMessage $message) use ($maxMessages): void {
            $this->handle($message);
            $this->handled++;
            if ($maxMessages !== null && $this->handled >= $maxMessages) {
                $this->stop();
            }
        });

        // A short wait, so that stop() (from a signal handler) is noticed between two messages.
        while (! $this->stopped && $this->channel->is_consuming()) {
            try {
                $this->channel->wait(null, false, $this->waitSeconds);
            } catch (AMQPTimeoutException) {
                // idle
            }
        }
        $this->channel->basic_cancel($tag);

        return $this->handled;
    }

    public function stop(): void
    {
        $this->stopped = true;
    }

    public function handle(AMQPMessage $message): void
    {
        $tag = $message->getDeliveryTag();
        $eventId = null;
        try {
            $envelope = EventEnvelope::fromBody($message->getBody());
            $eventId = $envelope->eventId;
            ($this->handler)($envelope);
        } catch (PoisonMessage $e) {
            $this->logger->warning('Poison message moved to the dead-letter queue', ['event_id' => $eventId, 'error' => FailureText::of($e)]);
            $this->deadLetter($message, $e);

            return;
        } catch (Throwable $e) {
            $delivery = $this->policy->deliveryNumber($message);
            if ($this->policy->shouldRetry($delivery)) {
                $this->logger->warning('Event handling failed, will be retried', ['event_id' => $eventId, 'delivery' => $delivery, 'error' => FailureText::of($e)]);
                $this->channel->basic_nack($tag, false, false);

                return;
            }
            $this->logger->error('Event handling failed, giving up: moved to the dead-letter queue', ['event_id' => $eventId, 'delivery' => $delivery, 'error' => FailureText::of($e)]);
            $this->deadLetter($message, $e);

            return;
        }

        $this->channel->basic_ack($tag);
    }

    private function deadLetter(AMQPMessage $message, Throwable $reason): void
    {
        /** @var array<string, mixed> $properties */
        $properties = $message->get_properties();
        $this->deadLetters->publish($this->topology->deadLetterQueue(), $message->getBody(), $properties, ['x-failure' => FailureText::of($reason)]);
        $this->channel->basic_ack($message->getDeliveryTag());
    }
}
