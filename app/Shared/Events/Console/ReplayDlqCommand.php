<?php

namespace App\Shared\Events\Console;

use App\Shared\Events\DlqReplayer;
use App\Shared\Events\DlqReplayInterrupted;
use App\Shared\Events\FailureText;
use App\Shared\Events\QueuePublisher;
use App\Shared\Events\RabbitMqConnection;
use App\Shared\Events\RabbitMqTopology;
use Illuminate\Console\Command;

class ReplayDlqCommand extends Command
{
    use RequiresRabbitMq;

    protected $signature = 'events:replay-dlq {--limit= : Most messages to move (default: all that are waiting)}';

    protected $description = 'Move messages from the dead-letter queue back to the work queue (docs/runbooks/replay-dlq.md)';

    public function handle(RabbitMqConnection $connection, RabbitMqTopology $topology): int
    {
        $option = $this->option('limit');
        $limit = $option === null ? null : filter_var($option, FILTER_VALIDATE_INT);
        if ($limit === false || ($limit !== null && $limit < 1)) {
            $this->error('--limit must be a positive integer.');

            return self::FAILURE;
        }
        if (! $this->brokerConfigured()) {
            return self::FAILURE;
        }

        $channel = $connection->channel();
        $replayer = new DlqReplayer($channel, $topology, new QueuePublisher($channel, (float) config()->integer('eventbus.rabbitmq.confirm_timeout')));
        try {
            $moved = $replayer->replay($limit);
        } catch (DlqReplayInterrupted $e) {
            $this->error("Replay stopped after moving {$e->moved} message(s) from {$topology->deadLetterQueue()} to {$topology->workQueue()}: ".FailureText::of($e->getPrevious() ?? $e).'. The message that failed is still in the dead-letter queue.');

            return self::FAILURE;
        }
        $this->info("Replayed {$moved} message(s) from {$topology->deadLetterQueue()} to {$topology->workQueue()}.");

        return self::SUCCESS;
    }
}
