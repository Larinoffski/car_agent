<?php

use App\Shared\Events\RabbitMqConnection;
use Mockery\MockInterface;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;

it('has nothing to consume under the log driver: it says so and fails', function (string $command) {
    expect(config('eventbus.driver'))->toBe('log');

    $this->artisan($command)->expectsOutputToContain('EVENT_BUS_DRIVER=log')->assertFailed();
})->with(['leads:notify-dealer', 'events:declare-topology', 'events:replay-dlq']);

/** @return MockInterface&AMQPChannel */
function brokerChannel(): MockInterface
{
    $channel = Mockery::mock(AMQPChannel::class);
    $connection = Mockery::mock(RabbitMqConnection::class);
    $connection->shouldReceive('channel')->andReturn($channel);
    app()->instance(RabbitMqConnection::class, $connection);
    config(['eventbus.driver' => 'rabbitmq']);

    return $channel;
}

it('declares the topology of the configured names', function () {
    $channel = brokerChannel();
    $channel->shouldReceive('exchange_declare')->once()->with('domain_events', 'topic', false, true, false);
    $channel->shouldReceive('queue_declare')->times(3);
    $channel->shouldReceive('queue_bind')->once()->with('leads.notify_dealer', 'domain_events', 'lead.created');

    $this->artisan('events:declare-topology')->expectsOutputToContain('leads.notify_dealer.dlq')->assertSuccessful();
});

it('refuses a limit that is not a positive integer when replaying', function () {
    brokerChannel();

    $this->artisan('events:replay-dlq', ['--limit' => '0'])->assertFailed();
});

it('reports how many messages it replayed', function () {
    $channel = brokerChannel();
    $channel->shouldReceive('queue_declare')->with('leads.notify_dealer.dlq', true)->andReturn(['leads.notify_dealer.dlq', 0, 0]);
    $channel->shouldReceive('set_nack_handler', 'set_return_listener', 'confirm_select');

    $this->artisan('events:replay-dlq')->expectsOutputToContain('Replayed 0 message(s)')->assertSuccessful();
});

it('reports how many messages it moved when a republish fails, and exits with a failure', function () {
    $channel = brokerChannel();
    $channel->shouldReceive('queue_declare')->with('leads.notify_dealer.dlq', true)->andReturn(['leads.notify_dealer.dlq', 2, 0]);
    $channel->shouldReceive('set_nack_handler', 'set_return_listener', 'confirm_select');
    $channel->shouldReceive('basic_get')->andReturn(
        (new AMQPMessage('{}'))->setDeliveryInfo(1, false, '', ''),
        (new AMQPMessage('{}'))->setDeliveryInfo(2, false, '', ''),
    );
    $channel->shouldReceive('basic_publish')->twice();
    $channel->shouldReceive('wait_for_pending_acks_returns')->once()->ordered();
    $channel->shouldReceive('wait_for_pending_acks_returns')->once()->ordered()->andThrow(new AMQPTimeoutException('timeout'));
    $channel->shouldReceive('basic_ack')->once()->with(1);

    $this->artisan('events:replay-dlq')
        ->expectsOutputToContain('Replay stopped after moving 1 message(s)')
        ->assertFailed();
});
