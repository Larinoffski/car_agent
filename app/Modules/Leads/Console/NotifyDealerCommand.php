<?php

namespace App\Modules\Leads\Console;

use App\Modules\Leads\Notification\NotifyDealer;
use App\Shared\Events\Console\RequiresRabbitMq;
use App\Shared\Events\EventEnvelope;
use App\Shared\Events\QueueConsumer;
use App\Shared\Events\QueuePublisher;
use App\Shared\Events\RabbitMqConnection;
use App\Shared\Events\RabbitMqTopology;
use App\Shared\Events\RetryPolicy;
use Illuminate\Console\Command;
use Psr\Log\LoggerInterface;

class NotifyDealerCommand extends Command
{
    use RequiresRabbitMq;

    protected $signature = 'leads:notify-dealer
        {--once : Handle one message and exit}
        {--max-messages= : Handle this many messages and exit (default: run until stopped)}';

    protected $description = 'Consume lead.created from RabbitMQ: mail the dealer and mark the lead sent (needs EVENT_BUS_DRIVER=rabbitmq)';

    public function handle(RabbitMqConnection $connection, RabbitMqTopology $topology, NotifyDealer $notify, LoggerInterface $logger): int
    {
        $option = $this->option('max-messages');
        $max = $this->option('once') ? 1 : ($option === null ? null : filter_var($option, FILTER_VALIDATE_INT));
        if ($max === false || ($max !== null && $max < 1)) {
            $this->error('--max-messages must be a positive integer.');

            return self::FAILURE;
        }
        if (! $this->brokerConfigured()) {
            return self::FAILURE;
        }

        $channel = $connection->channel();
        $consumer = new QueueConsumer(
            $channel,
            $topology,
            config()->integer('eventbus.rabbitmq.consumer.prefetch'),
            new RetryPolicy(config()->integer('eventbus.rabbitmq.consumer.max_deliveries'), $topology->workQueue()),
            new QueuePublisher($channel, (float) config()->integer('eventbus.rabbitmq.confirm_timeout')),
            fn (EventEnvelope $event) => $notify->handle($event),
            $logger,
            (float) config()->integer('eventbus.rabbitmq.consumer.wait_seconds'),
        );

        // SIGTERM (a container stop) and Ctrl-C finish the message in hand, then leave the loop.
        $this->trap([SIGTERM, SIGINT], fn () => $consumer->stop());
        $this->info("Consuming {$topology->workQueue()}; stop with SIGTERM or Ctrl-C.");
        $handled = $consumer->run($max);
        $this->info("Handled {$handled} message(s).");

        return self::SUCCESS;
    }
}
