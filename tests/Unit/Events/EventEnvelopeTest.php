<?php

use App\Shared\Events\EventEnvelope;
use App\Shared\Events\PoisonMessage;

it('reads the envelope the RabbitMQ bus publishes', function () {
    $envelope = EventEnvelope::fromBody('{"event_id":"11111111-1111-4111-8111-111111111111","name":"lead.created","payload":{"lead_id":7}}');

    expect($envelope->eventId)->toBe('11111111-1111-4111-8111-111111111111')
        ->and($envelope->name)->toBe('lead.created')
        ->and($envelope->payload)->toBe(['lead_id' => 7]);
});

it('calls a message poison when it cannot be an event', function (string $body) {
    expect(fn () => EventEnvelope::fromBody($body))->toThrow(PoisonMessage::class);
})->with([
    'not json' => ['{"event_id": '],
    'a json scalar' => ['"text"'],
    'no event id' => ['{"name":"lead.created","payload":{}}'],
    'an event id that is not a uuid' => ['{"event_id":"abc","name":"lead.created","payload":{}}'],
    'no name' => ['{"event_id":"11111111-1111-4111-8111-111111111111","payload":{}}'],
    'a payload that is not an object' => ['{"event_id":"11111111-1111-4111-8111-111111111111","name":"lead.created","payload":"x"}'],
    'empty' => [''],
]);

it('does not put the body into the message of the exception', function () {
    try {
        EventEnvelope::fromBody('jane.buyer@buyer.example {');
    } catch (PoisonMessage $e) {
        expect($e->getMessage())->not->toContain('jane');
    }
});
