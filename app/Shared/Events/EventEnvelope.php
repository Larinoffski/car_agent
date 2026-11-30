<?php

namespace App\Shared\Events;

use JsonException;

/** The body `RabbitMqEventBus` publishes: the event id, the name and the payload. */
final readonly class EventEnvelope
{
    /** @param  array<string, mixed>  $payload */
    public function __construct(public string $eventId, public string $name, public array $payload) {}

    /**
     * @throws PoisonMessage when the body cannot be an event. The message never quotes the body: it may hold personal data.
     */
    public static function fromBody(string $body): self
    {
        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new PoisonMessage('The message body is not valid JSON.');
        }

        if (! is_array($data)
            || ! is_string($data['event_id'] ?? null) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $data['event_id']) !== 1
            || ! is_string($data['name'] ?? null) || $data['name'] === ''
            || ! is_array($data['payload'] ?? null)) {
            throw new PoisonMessage('The message is not an event envelope: it needs an event_id (UUID), a name and a payload object.');
        }

        /** @var array<string, mixed> $payload */
        $payload = $data['payload'];

        return new self($data['event_id'], $data['name'], $payload);
    }
}
