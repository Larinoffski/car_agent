<?php

use App\Shared\Events\RabbitMqTopology;
use PhpAmqpLib\Wire\AMQPTable;

require_once __DIR__.'/AmqpHelpers.php';

function leadTopology(): RabbitMqTopology
{
    return new RabbitMqTopology('domain_events', 'leads.notify_dealer', 'lead.created', 30);
}

/** Records the declarations of one run. */
function declarationsOf(RabbitMqTopology $topology): array
{
    $calls = [];
    $channel = amqpMock();
    $channel->shouldReceive('exchange_declare')->andReturnUsing(function (...$args) use (&$calls) {
        $calls[] = ['exchange', $args];
    });
    $channel->shouldReceive('queue_declare')->andReturnUsing(function (string $queue, bool $passive, bool $durable, bool $exclusive, bool $autoDelete, bool $nowait, AMQPTable|array $arguments) use (&$calls) {
        $calls[] = ['queue', $queue, $passive, $durable, $exclusive, $autoDelete, $arguments instanceof AMQPTable ? $arguments->getNativeData() : $arguments];
    });
    $channel->shouldReceive('queue_bind')->andReturnUsing(function (...$args) use (&$calls) {
        $calls[] = ['bind', $args];
    });
    $topology->declare($channel);

    return $calls;
}

it('names the retry queue and the dead-letter queue after the work queue', function () {
    $topology = leadTopology();

    expect($topology->workQueue())->toBe('leads.notify_dealer')
        ->and($topology->retryQueue())->toBe('leads.notify_dealer.retry')
        ->and($topology->deadLetterQueue())->toBe('leads.notify_dealer.dlq');
});

it('declares the exchange, the work queue with a dead-letter path to the retry queue, the retry queue with a ttl back to the work queue, and the dead-letter queue', function () {
    $calls = declarationsOf(leadTopology());

    expect($calls[0])->toBe(['exchange', ['domain_events', 'topic', false, true, false]])
        // Durable, not exclusive, not auto-delete; a rejected message goes to the retry queue through the default exchange.
        ->and($calls[1])->toBe(['queue', 'leads.notify_dealer', false, true, false, false, ['x-dead-letter-exchange' => '', 'x-dead-letter-routing-key' => 'leads.notify_dealer.retry']])
        // After the ttl an expired message goes back to the work queue through the default exchange.
        ->and($calls[2])->toBe(['queue', 'leads.notify_dealer.retry', false, true, false, false, ['x-message-ttl' => 30000, 'x-dead-letter-exchange' => '', 'x-dead-letter-routing-key' => 'leads.notify_dealer']])
        ->and($calls[3])->toBe(['queue', 'leads.notify_dealer.dlq', false, true, false, false, []])
        ->and($calls[4])->toBe(['bind', ['leads.notify_dealer', 'domain_events', 'lead.created']])
        ->and($calls)->toHaveCount(5);
});

it('declares the same thing every time, so running it twice changes nothing', function () {
    expect(declarationsOf(leadTopology()))->toBe(declarationsOf(leadTopology()));
});
