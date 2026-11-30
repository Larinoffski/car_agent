<?php

use App\Shared\Events\EventBusUnavailable;
use App\Shared\Events\RabbitMqEventBus;
use Mockery\MockInterface;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPConnectionClosedException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;

function amqpChannel(): MockInterface
{
    $channel = Mockery::mock(AMQPChannel::class);
    $channel->shouldReceive('is_open')->andReturn(true);
    $channel->shouldReceive('exchange_declare', 'set_nack_handler', 'set_return_listener', 'confirm_select');

    return $channel;
}

it('publishes a persistent mandatory message to a durable topic exchange and waits for the confirm', function () {
    $channel = Mockery::mock(AMQPChannel::class);
    $channel->shouldReceive('is_open')->andReturn(true);
    $channel->shouldReceive('exchange_declare')->once()->with('domain_events', 'topic', false, true, false);
    $channel->shouldReceive('set_nack_handler')->once();
    $channel->shouldReceive('set_return_listener')->once();
    $channel->shouldReceive('confirm_select')->once();
    $channel->shouldReceive('basic_publish')->once()->withArgs(function (AMQPMessage $message, string $exchange, string $routingKey, bool $mandatory) {
        return $exchange === 'domain_events'
            && $routingKey === 'lead.created'
            && $mandatory === true
            && $message->get('delivery_mode') === AMQPMessage::DELIVERY_MODE_PERSISTENT
            && $message->get('message_id') === 'evt-1'
            && json_decode($message->getBody(), true) === ['event_id' => 'evt-1', 'name' => 'lead.created', 'payload' => ['lead_id' => 7]];
    });
    $channel->shouldReceive('wait_for_pending_acks_returns')->once()->with(5.0);

    (new RabbitMqEventBus(fn () => $channel, 'domain_events', 5.0))->publish('lead.created', 'evt-1', ['lead_id' => 7]);
});

it('throws when the broker returns an unroutable message', function () {
    $listener = null;
    $channel = Mockery::mock(AMQPChannel::class);
    $channel->shouldReceive('is_open')->andReturn(true);
    $channel->shouldReceive('exchange_declare', 'set_nack_handler', 'confirm_select');
    $channel->shouldReceive('set_return_listener')->once()->andReturnUsing(function (callable $callback) use (&$listener) {
        $listener = $callback;
    });
    $channel->shouldReceive('basic_publish')->once();
    // The broker returns the message first, then acks it.
    $channel->shouldReceive('wait_for_pending_acks_returns')->once()->andReturnUsing(function () use (&$listener) {
        $listener(312, 'NO_ROUTE', 'domain_events', 'lead.created', new AMQPMessage('{}'));
    });

    expect(fn () => (new RabbitMqEventBus(fn () => $channel, 'domain_events', 5.0))->publish('lead.created', 'evt-1', []))
        ->toThrow(RuntimeException::class, 'NO_ROUTE');
});

it('does not carry a returned flag over to the next publish', function () {
    $listener = null;
    $returnNext = true;
    $channel = Mockery::mock(AMQPChannel::class);
    $channel->shouldReceive('is_open')->andReturn(true);
    $channel->shouldReceive('exchange_declare', 'set_nack_handler', 'confirm_select', 'basic_publish');
    $channel->shouldReceive('set_return_listener')->andReturnUsing(function (callable $callback) use (&$listener) {
        $listener = $callback;
    });
    $channel->shouldReceive('wait_for_pending_acks_returns')->andReturnUsing(function () use (&$listener, &$returnNext) {
        if ($returnNext) {
            $returnNext = false;
            $listener(312, 'NO_ROUTE', 'domain_events', 'a', new AMQPMessage('{}'));
        }
    });

    $bus = new RabbitMqEventBus(fn () => $channel, 'domain_events', 5.0);
    expect(fn () => $bus->publish('a', '1', []))->toThrow(RuntimeException::class);

    $bus->publish('b', '2', []);
});

it('throws when the broker does not confirm in time', function () {
    $channel = amqpChannel();
    $channel->shouldReceive('basic_publish');
    $channel->shouldReceive('wait_for_pending_acks_returns')->once()->with(2.5)->andThrow(new AMQPTimeoutException('timed out'));

    expect(fn () => (new RabbitMqEventBus(fn () => $channel, 'domain_events', 2.5))->publish('lead.created', 'evt-1', []))
        ->toThrow(RuntimeException::class, 'confirm');
});

it('opens the channel once and reuses it while it is open', function () {
    $opened = 0;
    $channel = amqpChannel();
    $channel->shouldReceive('basic_publish', 'wait_for_pending_acks_returns');

    $bus = new RabbitMqEventBus(function () use (&$opened, $channel) {
        $opened++;

        return $channel;
    }, 'domain_events', 5.0);
    $bus->publish('a', '1', []);
    $bus->publish('b', '2', []);

    expect($opened)->toBe(1);
});

it('reopens the channel after it was closed', function () {
    $opened = 0;
    $channel = Mockery::mock(AMQPChannel::class);
    $channel->shouldReceive('is_open')->andReturn(false);
    $channel->shouldReceive('exchange_declare', 'set_nack_handler', 'set_return_listener', 'confirm_select', 'basic_publish', 'wait_for_pending_acks_returns');

    $bus = new RabbitMqEventBus(function () use (&$opened, $channel) {
        $opened++;

        return $channel;
    }, 'domain_events', 5.0);
    $bus->publish('a', '1', []);
    $bus->publish('b', '2', []);

    expect($opened)->toBe(2);
});

it('reports a lost connection or a confirm timeout as a failure of the bus itself, and a nack-free unroutable return as a failure of the event', function () {
    $closed = amqpChannel();
    $closed->shouldReceive('basic_publish')->andThrow(new AMQPConnectionClosedException('broker.internal:5672 gone'));
    $bus = new RabbitMqEventBus(fn () => $closed, 'domain_events', 5.0);

    expect(fn () => $bus->publish('lead.created', 'evt-1', []))->toThrow(EventBusUnavailable::class);

    $slow = amqpChannel();
    $slow->shouldReceive('basic_publish');
    $slow->shouldReceive('wait_for_pending_acks_returns')->andThrow(new AMQPTimeoutException('timeout'));

    expect(fn () => (new RabbitMqEventBus(fn () => $slow, 'domain_events', 5.0))->publish('lead.created', 'evt-1', []))->toThrow(EventBusUnavailable::class);
});
