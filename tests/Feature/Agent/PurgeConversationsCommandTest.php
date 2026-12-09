<?php

use App\Modules\Agent\Conversation\Models\Conversation;
use App\Modules\Agent\Conversation\Models\ConversationMessage;
use App\Modules\Agent\Conversation\Models\ConversationToolCall;
use App\Modules\Agent\Conversation\Models\ConversationTurn;
use App\Modules\Agent\Conversation\Models\PendingAction;
use App\Modules\Agent\Conversation\PendingActionService;
use App\Modules\Leads\Models\Lead;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/ConversationHelpers.php';

/** A conversation with a turn, a proposal and (optionally) a confirmed lead, last used `$days` days ago. */
function conversationUsedDaysAgo(int $days, bool $confirm = false): string
{
    $listing = agentListing(camry());
    $outcome = proposeLead($listing->id);
    if ($confirm) {
        app(PendingActionService::class)->confirm($outcome->conversationId, (string) $outcome->pendingAction?->public_id);
    }
    Conversation::query()->where('public_id', $outcome->conversationId)->update(['updated_at' => now()->subDays($days)]);

    return $outcome->conversationId;
}

it('deletes conversations older than the cutoff with everything of theirs, and keeps newer ones', function () {
    $old = conversationUsedDaysAgo(31);
    $recent = conversationUsedDaysAgo(29);
    $oldId = Conversation::byPublicId($old)->id;

    $this->artisan('conversations:purge')->assertSuccessful();

    expect(Conversation::query()->pluck('public_id')->all())->toBe([$recent])
        ->and(ConversationTurn::query()->where('conversation_id', $oldId)->count())->toBe(0)
        ->and(ConversationMessage::query()->where('conversation_id', $oldId)->count())->toBe(0)
        ->and(ConversationToolCall::query()->where('conversation_id', $oldId)->count())->toBe(0)
        ->and(PendingAction::query()->where('conversation_id', $oldId)->count())->toBe(0)
        ->and(ConversationTurn::query()->count())->toBe(1);
});

it('takes the cutoff from --days, and from config without it', function () {
    conversationUsedDaysAgo(10);

    $this->artisan('conversations:purge', ['--days' => 20])->assertSuccessful();
    expect(Conversation::query()->count())->toBe(1);

    config(['agent.retention.conversation_days' => 5]);
    $this->artisan('conversations:purge')->assertSuccessful();
    expect(Conversation::query()->count())->toBe(0);
});

it('leaves the leads alone, also the one of a confirmed action that is deleted with its conversation', function () {
    conversationUsedDaysAgo(40, confirm: true);

    $this->artisan('conversations:purge')->assertSuccessful();

    expect(Conversation::query()->count())->toBe(0)
        ->and(PendingAction::query()->count())->toBe(0)
        ->and(Lead::query()->count())->toBe(1)
        ->and(Lead::query()->firstOrFail()->email)->toBe('jane.buyer@buyer.example');
});

it('rejects a --days that is not a positive integer', function (string $days) {
    conversationUsedDaysAgo(40);

    $this->artisan('conversations:purge', ['--days' => $days])->assertFailed();

    expect(Conversation::query()->count())->toBe(1);
})->with(['zero' => '0', 'negative' => '-3', 'text' => 'week']);

it('refuses outside local and testing without --force', function (string $environment) {
    conversationUsedDaysAgo(40);
    app()->detectEnvironment(fn () => $environment);

    $this->artisan('conversations:purge')->assertFailed();
    expect(Conversation::query()->count())->toBe(1);

    $this->artisan('conversations:purge', ['--force' => true])->assertSuccessful();
    expect(Conversation::query()->count())->toBe(0);
})->with(['staging', 'production']);

it('is scheduled daily, with --force so that it also runs in production', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains((string) $event->command, 'conversations:purge'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('0 0 * * *')->and($events->first()->command)->toContain('--force');
});

// The traces of model calls (ADR 0064) have a retention of their own, `llm.retention.trace_days`, applied by the same command.

function traceDaysAgo(int $days, ?int $conversationId = null): void
{
    DB::table('llm_calls')->insert([
        'conversation_id' => $conversationId, 'purpose' => 'agent', 'provider' => 'fake', 'model' => 'm', 'attempt' => 1,
        'latency_ms' => 1, 'created_at' => now()->subDays($days),
    ]);
}

it('deletes the traces older than the trace retention and keeps newer ones', function () {
    config(['llm.retention.trace_days' => 90]);
    traceDaysAgo(91);
    traceDaysAgo(89);

    $this->artisan('conversations:purge')->expectsOutputToContain('model-call traces')->assertSuccessful();

    expect(DB::table('llm_calls')->count())->toBe(1)
        ->and(now()->diffInDays(DB::table('llm_calls')->value('created_at'), true))->toBeLessThan(90);
});

it('keeps the trace of a purged conversation until the trace retention, without the link', function () {
    $conversation = Conversation::byPublicId(conversationUsedDaysAgo(31));
    traceDaysAgo(31, $conversation->id);
    $before = DB::table('llm_calls')->count();

    $this->artisan('conversations:purge')->assertSuccessful();

    // The turn of the conversation wrote traces too: all of them stay, none points at the conversation any more.
    expect(Conversation::query()->count())->toBe(0)
        ->and($before)->toBeGreaterThan(1)
        ->and(DB::table('llm_calls')->count())->toBe($before)
        ->and(DB::table('llm_calls')->whereNotNull('conversation_id')->count())->toBe(0);
});

it('does not touch the traces when it refuses to run', function () {
    traceDaysAgo(400);
    app()->detectEnvironment(fn () => 'production');

    $this->artisan('conversations:purge')->assertFailed();

    expect(DB::table('llm_calls')->count())->toBe(1);
});

it('never keeps traces for less than the conversations it keeps: a shorter trace retention is raised to the conversation retention', function () {
    config(['llm.retention.trace_days' => 5, 'agent.retention.conversation_days' => 30]);
    traceDaysAgo(20);
    traceDaysAgo(40);

    $this->artisan('conversations:purge')->expectsOutputToContain('older than 30 days')->assertSuccessful();

    expect(DB::table('llm_calls')->count())->toBe(1)
        ->and(now()->diffInDays(DB::table('llm_calls')->value('created_at'), true))->toBeLessThan(30);
});

it('does not delete the traces of the conversations a longer --days keeps', function () {
    config(['llm.retention.trace_days' => 5, 'agent.retention.conversation_days' => 30]);
    traceDaysAgo(80);

    $this->artisan('conversations:purge --days=100')->expectsOutputToContain('older than 100 days')->assertSuccessful();

    expect(DB::table('llm_calls')->count())->toBe(1);
});
