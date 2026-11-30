<?php

use App\Shared\Events\DlqReplayer;
use App\Shared\Events\DlqReplayInterrupted;
use App\Shared\Events\QueuePublisher;
use App\Shared\Events\RabbitMqTopology;
use Mockery\MockInterface;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

require_once __DIR__.'/AmqpHelpers.php';

/** @return array{0: DlqReplayer, 1: MockInterface, 2: MockInterface} */
function replayerWith(array $dead): array
{
    $channel = amqpMock();
    $channel->shouldReceive('queue_declare')->with('leads.notify_dealer.dlq', true)->andReturn(['leads.notify_dealer.dlq', count($dead), 0]);
    $messages = $dead;
    $channel->shouldReceive('basic_get')->with('leads.notify_dealer.dlq', false)->andReturnUsing(function () use (&$messages) {
        return array_shift($messages);
    });
    $publisher = Mockery::mock(QueuePublisher::class);

    return [new DlqReplayer($channel, new RabbitMqTopology('domain_events', 'leads.notify_dealer', 'lead.created', 30), $publisher), $channel, $publisher];
}

it('moves messages from the dead-letter queue back to the work queue and acks each one after the confirm', function () {
    [$replayer, $channel, $publisher] = replayerWith([delivered(leadEventBody(), 4), delivered(leadEventBody('22222222-2222-4222-8222-222222222222'), 5)]);
    $publisher->shouldReceive('publish')->once()->ordered()->with('leads.notify_dealer', leadEventBody(), Mockery::type('array'));
    $channel->shouldReceive('basic_ack')->once()->ordered()->with(4);
    $publisher->shouldReceive('publish')->once()->ordered()->with('leads.notify_dealer', Mockery::type('string'), Mockery::type('array'));
    $channel->shouldReceive('basic_ack')->once()->ordered()->with(5);

    expect($replayer->replay(null))->toBe(2);
});

it('stops at the limit and leaves the rest in the dead-letter queue', function () {
    [$replayer, $channel, $publisher] = replayerWith([delivered(leadEventBody(), 1), delivered(leadEventBody(), 2), delivered(leadEventBody(), 3)]);
    $publisher->shouldReceive('publish')->twice();
    $channel->shouldReceive('basic_ack')->twice();

    expect($replayer->replay(2))->toBe(2);
});

it('does nothing for an empty dead-letter queue', function () {
    [$replayer] = replayerWith([]);

    expect($replayer->replay(null))->toBe(0);
});

it('starts the message afresh: the x-death history is dropped, the rest of the properties are kept', function () {
    $deaths = [['queue' => 'leads.notify_dealer', 'reason' => 'rejected', 'count' => 5]];
    [$replayer, $channel, $publisher] = replayerWith([delivered(leadEventBody(), 1, $deaths)]);
    $publisher->shouldReceive('publish')->once()->withArgs(function (string $queue, string $body, array $properties) {
        $headers = $properties['application_headers'] ?? null;

        return ! array_key_exists('x-death', $headers instanceof AMQPTable ? $headers->getNativeData() : (array) $headers)
            && $properties['content_type'] === 'application/json'
            && $properties['delivery_mode'] === AMQPMessage::DELIVERY_MODE_PERSISTENT;
    });
    $channel->shouldReceive('basic_ack')->once();

    $replayer->replay(null);
});

it('does not ack a message whose republish failed, so it stays in the dead-letter queue', function () {
    [$replayer, $channel, $publisher] = replayerWith([delivered(leadEventBody(), 1)]);
    $publisher->shouldReceive('publish')->once()->andThrow(new RuntimeException('not confirmed'));
    $channel->shouldNotReceive('basic_ack');

    expect(fn () => $replayer->replay(null))->toThrow(RuntimeException::class);
});

it('stops at a failed republish and says how many messages were moved before it', function () {
    [$replayer, $channel, $publisher] = replayerWith([delivered(leadEventBody(), 1), delivered(leadEventBody(), 2), delivered(leadEventBody(), 3)]);
    $publisher->shouldReceive('publish')->once()->ordered();
    $channel->shouldReceive('basic_ack')->once()->ordered()->with(1);
    $publisher->shouldReceive('publish')->once()->ordered()->andThrow(new RuntimeException('not confirmed'));

    try {
        $replayer->replay(null);
        $this->fail('The failure was swallowed.');
    } catch (DlqReplayInterrupted $e) {
        expect($e->moved)->toBe(1)->and($e->getPrevious())->toBeInstanceOf(RuntimeException::class);
    }
});
