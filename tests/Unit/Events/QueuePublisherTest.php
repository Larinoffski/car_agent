<?php

use App\Shared\Events\QueuePublisher;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;

require_once __DIR__.'/AmqpHelpers.php';

it('publishes a persistent mandatory message to a queue through the default exchange and waits for the confirm', function () {
    $channel = amqpMock();
    $channel->shouldReceive('set_return_listener')->once();
    $channel->shouldReceive('set_nack_handler')->once();
    $channel->shouldReceive('confirm_select')->once();
    $channel->shouldReceive('basic_publish')->once()->withArgs(function (AMQPMessage $m, string $exchange, string $key, bool $mandatory) {
        return $exchange === '' && $key === 'work' && $mandatory === true && $m->getBody() === 'body'
            && $m->get('delivery_mode') === AMQPMessage::DELIVERY_MODE_PERSISTENT
            && $m->get('message_id') === 'evt-1'
            && $m->get('application_headers')->getNativeData() === ['x-failure' => 'why'];
    });
    $channel->shouldReceive('wait_for_pending_acks_returns')->once()->with(5.0);

    (new QueuePublisher($channel, 5.0))->publish('work', 'body', ['message_id' => 'evt-1'], ['x-failure' => 'why']);
});

it('throws when the broker returns the message as unroutable', function () {
    $listener = null;
    $channel = amqpMock();
    $channel->shouldReceive('set_nack_handler', 'confirm_select');
    $channel->shouldReceive('set_return_listener')->once()->andReturnUsing(function (callable $callback) use (&$listener) {
        $listener = $callback;
    });
    $channel->shouldReceive('basic_publish')->once();
    $channel->shouldReceive('wait_for_pending_acks_returns')->once()->andReturnUsing(function () use (&$listener) {
        $listener(312, 'NO_ROUTE', '', 'work', new AMQPMessage(''));
    });

    expect(fn () => (new QueuePublisher($channel, 5.0))->publish('work', 'body'))->toThrow(RuntimeException::class, 'NO_ROUTE');
});

it('throws when the broker does not confirm in time', function () {
    $channel = amqpMock();
    $channel->shouldReceive('set_nack_handler', 'confirm_select', 'set_return_listener', 'basic_publish');
    $channel->shouldReceive('wait_for_pending_acks_returns')->andThrow(new AMQPTimeoutException('timeout'));

    expect(fn () => (new QueuePublisher($channel, 5.0))->publish('work', 'body'))->toThrow(RuntimeException::class, 'did not confirm');
});
