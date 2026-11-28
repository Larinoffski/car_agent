<?php

namespace App\Shared\Events;

use Closure;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Exchange\AMQPExchangeType;
use PhpAmqpLib\Message\AMQPMessage;
use RuntimeException;

/**
 * Publishes to a durable topic exchange with persistent messages and publisher confirms.
 * The routing key is the event name. A message no queue accepts (basic.return) or a missing confirm within
 * the timeout makes publish() throw: an event is never lost silently. The channel is opened lazily and reopened when it is closed.
 */
final class RabbitMqEventBus implements EventBus
{
    private ?AMQPChannel $channel = null;

    private ?string $returned = null;

    /**
     * @param  Closure(): AMQPChannel  $openChannel
     */
    public function __construct(
        private readonly Closure $openChannel,
        private readonly string $exchange,
        private readonly float $confirmTimeout,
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

        $this->takeReturned();
        $channel->basic_publish($message, $this->exchange, $name, true);

        try {
            $channel->wait_for_pending_acks_returns($this->confirmTimeout);
        } catch (AMQPTimeoutException $e) {
            throw new RuntimeException("RabbitMQ did not confirm event [{$eventId}] within {$this->confirmTimeout}s.", 0, $e);
        }

        if (($reason = $this->takeReturned()) !== null) {
            throw new RuntimeException("RabbitMQ returned event [{$eventId}] as unroutable: {$reason}.");
        }
    }

    private function takeReturned(): ?string
    {
        $returned = $this->returned;
        $this->returned = null;

        return $returned;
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
        $channel->set_return_listener(function (int $code, string $reason): void {
            $this->returned = "{$reason} ({$code})";
        });
        $channel->confirm_select();

        return $this->channel = $channel;
    }
}
