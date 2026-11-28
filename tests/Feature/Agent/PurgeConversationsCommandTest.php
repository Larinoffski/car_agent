<?php

use App\Modules\Agent\Conversation\Models\Conversation;
use App\Modules\Agent\Conversation\Models\ConversationMessage;
use App\Modules\Agent\Conversation\Models\ConversationToolCall;
use App\Modules\Agent\Conversation\Models\ConversationTurn;
use App\Modules\Agent\Conversation\Models\PendingAction;
use App\Modules\Agent\Conversation\PendingActionService;
use App\Modules\Leads\Models\Lead;
use Illuminate\Console\Scheduling\Schedule;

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
