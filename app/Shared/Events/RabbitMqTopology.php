<?php

namespace App\Shared\Events;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exchange\AMQPExchangeType;
use PhpAmqpLib\Wire\AMQPTable;

/**
 * The broker objects of one consumer (ADR 0069), declared idempotently: declaring an object that exists with the same
 * arguments does nothing, so `events:declare-topology` can run on every deploy. Changing an argument (the retry
 * delay) of a queue that exists makes the broker refuse the declaration (PRECONDITION_FAILED); delete the queue first.
 *
 *   exchange (topic, durable)  --binding key-->  work queue
 *   work queue    --rejected-->  retry queue   (dead-letter through the default exchange, by queue name)
 *   retry queue   --ttl------->  work queue    (the same way)
 *   dead-letter queue: filled by the consumer, emptied by `events:replay-dlq`
 */
final readonly class RabbitMqTopology
{
    public function __construct(
        private string $exchange,
        private string $queue,
        private string $bindingKey,
        private int $retryDelaySeconds,
    ) {}

    public function workQueue(): string
    {
        return $this->queue;
    }

    public function retryQueue(): string
    {
        return $this->queue.'.retry';
    }

    public function deadLetterQueue(): string
    {
        return $this->queue.'.dlq';
    }

    public function declare(AMQPChannel $channel): void
    {
        $channel->exchange_declare($this->exchange, AMQPExchangeType::TOPIC, false, true, false);

        // The default exchange (the empty name) routes a dead-lettered message to the queue named by the routing key.
        $channel->queue_declare($this->workQueue(), false, true, false, false, false, new AMQPTable([
            'x-dead-letter-exchange' => '',
            'x-dead-letter-routing-key' => $this->retryQueue(),
        ]));
        $channel->queue_declare($this->retryQueue(), false, true, false, false, false, new AMQPTable([
            'x-message-ttl' => $this->retryDelaySeconds * 1000,
            'x-dead-letter-exchange' => '',
            'x-dead-letter-routing-key' => $this->workQueue(),
        ]));
        $channel->queue_declare($this->deadLetterQueue(), false, true, false, false, false, []);

        $channel->queue_bind($this->workQueue(), $this->exchange, $this->bindingKey);
    }
}
