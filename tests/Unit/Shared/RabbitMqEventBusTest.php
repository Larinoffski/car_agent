<?php

use App\Shared\Events\RabbitMqEventBus;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;

it('publishes a persistent message to a durable topic exchange and waits for the confirm', function () {
    $channel = Mockery::mock(AMQPChannel::class);
    $channel->shouldReceive('is_open')->andReturn(true);
    $channel->shouldReceive('exchange_declare')->once()->with('domain_events', 'topic', false, true, false);
    $channel->shouldReceive('set_nack_handler')->once();
    $channel->shouldReceive('confirm_select')->once();
    $channel->shouldReceive('basic_publish')->once()->withArgs(function (AMQPMessage $message, string $exchange, string $routingKey) {
        return $exchange === 'domain_events'
            && $routingKey === 'lead.created'
            && $message->get('delivery_mode') === AMQPMessage::DELIVERY_MODE_PERSISTENT
            && $message->get('message_id') === 'evt-1'
            && json_decode($message->getBody(), true) === ['event_id' => 'evt-1', 'name' => 'lead.created', 'payload' => ['lead_id' => 7]];
    });
    $channel->shouldReceive('wait_for_pending_acks')->once();

    (new RabbitMqEventBus(fn () => $channel, 'domain_events'))->publish('lead.created', 'evt-1', ['lead_id' => 7]);
});

it('opens the channel once and reuses it while it is open', function () {
    $opened = 0;
    $channel = Mockery::mock(AMQPChannel::class);
    $channel->shouldReceive('is_open')->andReturn(true);
    $channel->shouldReceive('exchange_declare', 'set_nack_handler', 'confirm_select', 'basic_publish', 'wait_for_pending_acks');

    $bus = new RabbitMqEventBus(function () use (&$opened, $channel) {
        $opened++;

        return $channel;
    }, 'domain_events');
    $bus->publish('a', '1', []);
    $bus->publish('b', '2', []);

    expect($opened)->toBe(1);
});

it('reopens the channel after it was closed', function () {
    $opened = 0;
    $channel = Mockery::mock(AMQPChannel::class);
    $channel->shouldReceive('is_open')->andReturn(false);
    $channel->shouldReceive('exchange_declare', 'set_nack_handler', 'confirm_select', 'basic_publish', 'wait_for_pending_acks');

    $bus = new RabbitMqEventBus(function () use (&$opened, $channel) {
        $opened++;

        return $channel;
    }, 'domain_events');
    $bus->publish('a', '1', []);
    $bus->publish('b', '2', []);

    expect($opened)->toBe(2);
});
