<?php

use App\Shared\Events\EventEnvelope;
use App\Shared\Events\PoisonMessage;
use App\Shared\Events\QueueConsumer;
use App\Shared\Events\QueuePublisher;
use App\Shared\Events\RabbitMqTopology;
use App\Shared\Events\RetryPolicy;
use Mockery\MockInterface;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

require_once __DIR__.'/AmqpHelpers.php';

/**
 * @param  Closure(EventEnvelope): void  $handler
 * @return array{0: QueueConsumer, 1: MockInterface, 2: MockInterface}
 */
function consumerWith(Closure $handler, int $maxDeliveries = 3): array
{
    $channel = amqpMock();
    $dead = Mockery::mock(QueuePublisher::class);
    $topology = new RabbitMqTopology('domain_events', 'leads.notify_dealer', 'lead.created', 30);
    $consumer = new QueueConsumer($channel, $topology, 5, new RetryPolicy($maxDeliveries, 'leads.notify_dealer'), $dead, $handler, new NullLogger, 0.01);

    return [$consumer, $channel, $dead];
}

it('acks a message only after the handler returned', function () {
    $order = [];
    [$consumer, $channel, $dead] = consumerWith(function (EventEnvelope $e) use (&$order) {
        $order[] = 'handled '.$e->eventId;
    });
    $channel->shouldReceive('basic_ack')->once()->with(7)->andReturnUsing(function () use (&$order) {
        $order[] = 'acked';
    });

    $consumer->handle(delivered(leadEventBody(), 7));

    expect($order)->toBe(['handled 11111111-1111-4111-8111-111111111111', 'acked']);
});

it('does not ack when the handler fails and the message may be tried again: it rejects it without requeue, so the broker dead-letters it to the retry queue', function () {
    [$consumer, $channel] = consumerWith(fn () => throw new RuntimeException('mail server down'));
    $channel->shouldReceive('basic_nack')->once()->with(7, false, false);
    $channel->shouldNotReceive('basic_ack');

    $consumer->handle(delivered(leadEventBody(), 7));
});

it('moves the message to the dead-letter queue and acks once the delivery limit is reached', function () {
    [$consumer, $channel, $dead] = consumerWith(fn () => throw new RuntimeException('mail server down'), 3);
    $deaths = [['queue' => 'leads.notify_dealer', 'reason' => 'rejected', 'count' => 2]];
    $dead->shouldReceive('publish')->once()->ordered()->withArgs(function (string $queue, string $body, array $properties, array $headers) {
        return $queue === 'leads.notify_dealer.dlq' && $body === leadEventBody() && $headers['x-failure'] === 'RuntimeException';
    });
    $channel->shouldReceive('basic_ack')->once()->ordered()->with(7);
    $channel->shouldNotReceive('basic_nack');

    $consumer->handle(delivered(leadEventBody(), 7, $deaths));
});

it('moves a poison message to the dead-letter queue at once, whatever the delivery count', function (string $body, ?Closure $handler) {
    [$consumer, $channel, $dead] = consumerWith($handler ?? fn () => throw new PoisonMessage('unknown lead'), 5);
    $dead->shouldReceive('publish')->once()->ordered()->with('leads.notify_dealer.dlq', $body, Mockery::type('array'), Mockery::type('array'));
    $channel->shouldReceive('basic_ack')->once()->ordered()->with(1);
    $channel->shouldNotReceive('basic_nack');

    $consumer->handle(delivered($body));
})->with([
    'malformed json' => ['{"event_id": ', null],
    'no event id' => ['{"name":"lead.created","payload":{}}', null],
    'the handler calls it poison' => [leadEventBody(), null],
]);

it('does not run the handler for a malformed message', function () {
    $called = false;
    [$consumer, $channel, $dead] = consumerWith(function () use (&$called) {
        $called = true;
    });
    $dead->shouldReceive('publish')->once();
    $channel->shouldReceive('basic_ack')->once();

    $consumer->handle(delivered('not json'));

    expect($called)->toBeFalse();
});

it('does not ack when the dead-letter publish fails, so the message is not lost', function () {
    [$consumer, $channel, $dead] = consumerWith(fn () => throw new PoisonMessage('unknown lead'));
    $dead->shouldReceive('publish')->once()->andThrow(new RuntimeException('not confirmed'));
    $channel->shouldNotReceive('basic_ack');

    expect(fn () => $consumer->handle(delivered(leadEventBody())))->toThrow(RuntimeException::class, 'not confirmed');
});

it('keeps contact details out of the log', function () {
    $records = [];
    $logger = Mockery::mock(LoggerInterface::class);
    $logger->shouldReceive('warning', 'info', 'error')->andReturnUsing(function (string $message, array $context = []) use (&$records) {
        $records[] = $message.json_encode($context);
    });
    $channel = amqpMock();
    $channel->shouldReceive('basic_nack');
    $consumer = new QueueConsumer($channel, new RabbitMqTopology('e', 'q', 'k', 1), 5, new RetryPolicy(3, 'q'), Mockery::mock(QueuePublisher::class),
        fn () => throw new RuntimeException('Mail to jane.buyer@buyer.example failed'), $logger, 0.01);

    $consumer->handle(delivered(leadEventBody()));

    expect(implode(' ', $records))->not->toContain('jane')->not->toContain('buyer.example')->not->toContain('Mail to')->toContain('RuntimeException');
});

/** A channel that delivers the given messages to the registered callback, one per wait(), then times out. */
function consumingChannel(array $messages, ?Closure $onIdle = null): MockInterface
{
    $callback = null;
    $consuming = true;
    $channel = amqpMock();
    $channel->shouldReceive('basic_qos')->once()->with(0, 5, false);
    $channel->shouldReceive('basic_consume')->once()->withArgs(fn (string $queue, string $tag, bool $noLocal, bool $noAck) => $queue === 'leads.notify_dealer' && $noAck === false)
        ->andReturnUsing(function (...$args) use (&$callback) {
            $callback = $args[6];

            return 'tag';
        });
    $channel->shouldReceive('is_consuming')->andReturnUsing(function () use (&$consuming) {
        return $consuming;
    });
    $channel->shouldReceive('wait')->andReturnUsing(function () use (&$callback, &$messages, $onIdle) {
        $next = array_shift($messages);
        if ($next === null) {
            if ($onIdle !== null) {
                $onIdle();
            }
            throw new AMQPTimeoutException('idle');
        }
        $callback($next);
    });
    $channel->shouldReceive('basic_cancel')->andReturnUsing(function () use (&$consuming) {
        $consuming = false;
    });

    return $channel;
}

it('consumes with a bounded prefetch and manual acks until it has handled the maximum number of messages', function () {
    $handled = [];
    $channel = consumingChannel([delivered(leadEventBody('11111111-1111-4111-8111-111111111111'), 1), delivered(leadEventBody('22222222-2222-4222-8222-222222222222'), 2), delivered(leadEventBody('33333333-3333-4333-8333-333333333333'), 3)]);
    $channel->shouldReceive('basic_ack')->twice();
    $consumer = new QueueConsumer($channel, new RabbitMqTopology('domain_events', 'leads.notify_dealer', 'lead.created', 30), 5, new RetryPolicy(3, 'leads.notify_dealer'),
        Mockery::mock(QueuePublisher::class), function (EventEnvelope $e) use (&$handled) {
            $handled[] = $e->eventId;
        }, new NullLogger, 0.01);

    $count = $consumer->run(2);

    expect($count)->toBe(2)->and($handled)->toHaveCount(2);
});

it('stops when asked to, between two messages', function () {
    $consumer = null;
    $channel = consumingChannel([], function () use (&$consumer) {
        $consumer->stop();
    });
    $consumer = new QueueConsumer($channel, new RabbitMqTopology('domain_events', 'leads.notify_dealer', 'lead.created', 30), 5, new RetryPolicy(3, 'leads.notify_dealer'),
        Mockery::mock(QueuePublisher::class), fn () => null, new NullLogger, 0.01);

    expect($consumer->run(null))->toBe(0);
});

it('puts only the class of an arbitrary failure into the x-failure header: the message may hold a name or an address', function () {
    [$consumer, $channel, $dead] = consumerWith(fn () => throw new RuntimeException('Mail to anna.p@mail.example, subject "Request #4 about BMW of Anna Petrova", failed'), 1);
    $dead->shouldReceive('publish')->once()->withArgs(function (string $queue, string $body, array $properties, array $headers) {
        return $headers['x-failure'] === 'RuntimeException';
    });
    $channel->shouldReceive('basic_ack')->once();

    $consumer->handle(delivered(leadEventBody(), 7));
});
