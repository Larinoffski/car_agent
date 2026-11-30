<?php

namespace App\Shared\Events;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use RuntimeException;

/**
 * Puts a message straight into a named queue (the default exchange routes by queue name), persistent, mandatory,
 * and waits for the broker's confirm. A message the broker returns or does not confirm makes publish() throw, so
 * the dead-letter and replay paths never drop a message silently.
 */
class QueuePublisher
{
    private ?string $returned = null;

    public function __construct(private readonly AMQPChannel $channel, private readonly float $confirmTimeout)
    {
        $channel->set_nack_handler(static function (): never {
            throw new RuntimeException('RabbitMQ did not confirm the published message (nack).');
        });
        $channel->set_return_listener(function (int $code, string $reason): void {
            $this->returned = "{$reason} ({$code})";
        });
        $channel->confirm_select();
    }

    /**
     * @param  array<string, mixed>  $properties  AMQP properties; application_headers may be among them.
     * @param  array<string, mixed>  $headers  Headers added to those of $properties.
     */
    public function publish(string $queue, string $body, array $properties = [], array $headers = []): void
    {
        $existing = ($properties['application_headers'] ?? null) instanceof AMQPTable ? $properties['application_headers']->getNativeData() : [];
        unset($properties['application_headers']);
        $all = array_merge($existing, $headers);
        if ($all !== []) {
            $properties['application_headers'] = new AMQPTable($all);
        }

        $this->takeReturned();
        $this->channel->basic_publish(
            new AMQPMessage($body, $properties + ['content_type' => 'application/json', 'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT]),
            '',
            $queue,
            true,
        );

        try {
            $this->channel->wait_for_pending_acks_returns($this->confirmTimeout);
        } catch (AMQPTimeoutException $e) {
            throw new RuntimeException("RabbitMQ did not confirm the message for queue [{$queue}] within {$this->confirmTimeout}s.", 0, $e);
        }

        if (($reason = $this->takeReturned()) !== null) {
            throw new RuntimeException("RabbitMQ returned the message for queue [{$queue}] as unroutable: {$reason}.");
        }
    }

    private function takeReturned(): ?string
    {
        $returned = $this->returned;
        $this->returned = null;

        return $returned;
    }
}
