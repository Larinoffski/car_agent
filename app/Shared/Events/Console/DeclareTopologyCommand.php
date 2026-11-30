<?php

namespace App\Shared\Events\Console;

use App\Shared\Events\RabbitMqConnection;
use App\Shared\Events\RabbitMqTopology;
use Illuminate\Console\Command;

class DeclareTopologyCommand extends Command
{
    use RequiresRabbitMq;

    protected $signature = 'events:declare-topology';

    protected $description = 'Declare the exchange, the work queue, the retry queue and the dead-letter queue of the lead consumer (idempotent)';

    public function handle(RabbitMqConnection $connection, RabbitMqTopology $topology): int
    {
        if (! $this->brokerConfigured()) {
            return self::FAILURE;
        }

        $topology->declare($connection->channel());
        $this->info("Declared: {$topology->workQueue()}, {$topology->retryQueue()}, {$topology->deadLetterQueue()}.");

        return self::SUCCESS;
    }
}
