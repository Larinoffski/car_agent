<?php

namespace App\Modules\Agent\Console;

use App\Modules\Agent\Conversation\Models\Conversation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PurgeConversationsCommand extends Command
{
    protected $signature = 'conversations:purge
        {--days= : Delete conversations not used for this many days (default: agent.retention.conversation_days)}
        {--force : Run outside local and testing}';

    protected $description = 'Delete conversations, with their turns, messages, tool calls and pending actions, that were not used for a number of days (leads are kept), and the model-call traces older than llm.retention.trace_days';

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

        // The traces of model calls hold no text, only metadata and cost, and have a retention of their own. Their link to a
        // purged conversation is cleared by the foreign key; the rows stay until they are older than `llm.retention.trace_days`.
        // The cost ceiling of a conversation reads its traces (ADR 0066), so they are never kept for less than the conversations: a shorter setting is raised.
        $traceDays = max(config()->integer('llm.retention.trace_days'), config()->integer('agent.retention.conversation_days'), $days);
        $traces = DB::table('llm_calls')->where('created_at', '<', now()->subDays($traceDays))->delete();

        $this->info("Deleted {$deleted} conversations not used for {$days} days.");
        $this->info("Deleted {$traces} model-call traces older than {$traceDays} days.");

        return self::SUCCESS;
    }
}
