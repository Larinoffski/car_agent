<?php

namespace App\Modules\Agent\Console;

use App\Modules\Agent\Conversation\Models\Conversation;
use Illuminate\Console\Command;

class PurgeConversationsCommand extends Command
{
    protected $signature = 'conversations:purge
        {--days= : Delete conversations not used for this many days (default: agent.retention.conversation_days)}
        {--force : Run outside local and testing}';

    protected $description = 'Delete conversations, with their turns, messages, tool calls and pending actions, that were not used for a number of days; leads are kept';

    public function handle(): int
    {
        $option = $this->option('days');
        $days = $option === null ? config()->integer('agent.retention.conversation_days') : filter_var($option, FILTER_VALIDATE_INT);

        if ($days === false || $days < 1) {
            $this->error('--days must be a positive integer.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->laravel->environment(['local', 'testing'])) {
            $this->error('This deletes conversations, which hold contact details; outside local and testing it needs --force.');

            return self::FAILURE;
        }

        // The foreign keys cascade to turns, messages, tool calls and pending actions, confirmed ones included. A lead
        // does not point to its action, so it stays; only the copy of its details in the action is deleted.
        $deleted = Conversation::query()->where('updated_at', '<', now()->subDays($days))->toBase()->delete();

        $this->info("Deleted {$deleted} conversations not used for {$days} days.");

        return self::SUCCESS;
    }
}
