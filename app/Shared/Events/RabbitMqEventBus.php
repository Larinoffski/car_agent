<?php

namespace App\Shared\Events;

use Closure;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exchange\AMQPExchangeType;
use PhpAmqpLib\Message\AMQPMessage;
use RuntimeException;

/**
 * Publishes to a durable topic exchange with persistent messages and publisher confirms.
 * The routing key is the event name. The channel is opened lazily and reopened when it is closed.
 */
final class RabbitMqEventBus implements EventBus
{
    private ?AMQPChannel $channel = null;

    /**
     * @param  Closure(): AMQPChannel  $openChannel
     */
    public function __construct(
        private readonly Closure $openChannel,
        private readonly string $exchange,
    ) {}

    public function publish(string $name, string $eventId, array $payload): void
    {
        $channel = $this->channel();

        $message = new AMQPMessage(
            json_encode(['event_id' => $eventId, 'name' => $name, 'payload' => $payload], JSON_THROW_ON_ERROR),
            [
                'content_type' => 'application/json',
                'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                'message_id' => $eventId,
                'type' => $name,
            ],
        );

        $channel->basic_publish($message, $this->exchange, $name);
        $channel->wait_for_pending_acks();
    }

    private function channel(): AMQPChannel
    {
        if ($this->channel?->is_open()) {
            return $this->channel;
        }

        $channel = ($this->openChannel)();
        $channel->exchange_declare($this->exchange, AMQPExchangeType::TOPIC, false, true, false);
        $channel->set_nack_handler(static function (): never {
            throw new RuntimeException('RabbitMQ did not confirm the published event (nack).');
        });
        $channel->confirm_select();

        return $this->channel = $channel;
    }
}
