<?php

use App\Shared\Events\RabbitMqConnection;
use Mockery\MockInterface;
use PhpAmqpLib\Channel\AMQPChannel;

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
