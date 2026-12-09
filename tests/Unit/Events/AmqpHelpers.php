<?php

use Mockery\MockInterface;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

// Helpers of the unit tests of the consumer side; each test file requires it, so a file can be run alone.

function amqpMock(): MockInterface
{
    return Mockery::mock(AMQPChannel::class);
}

/**
 * A message as the broker delivers it. $deaths are the entries of the x-death header,
 * e.g. [['queue' => 'leads.notify_dealer', 'reason' => 'rejected', 'count' => 2]].
 *
 * @param  list<array<string, mixed>>  $deaths
 */
function delivered(string $body, int $tag = 1, array $deaths = []): AMQPMessage
{
    $properties = ['content_type' => 'application/json', 'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT];
    if ($deaths !== []) {
        $properties['application_headers'] = new AMQPTable(['x-death' => $deaths]);
    }

    return (new AMQPMessage($body, $properties))->setDeliveryInfo($tag, false, 'domain_events', 'lead.created');
}

function leadEventBody(string $eventId = '11111111-1111-4111-8111-111111111111'): string
{
    return (string) json_encode(['event_id' => $eventId, 'name' => 'lead.created', 'payload' => ['lead_id' => 7, 'listing_id' => 8, 'dealer_id' => 9]]);
}
