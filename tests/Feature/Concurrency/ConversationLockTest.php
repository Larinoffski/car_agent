<?php

use App\Modules\Agent\Conversation\ConversationBusy;
use App\Modules\Agent\Conversation\ConversationService;
use App\Modules\Agent\Conversation\Models\Conversation;
use App\Modules\Agent\Conversation\Models\ConversationMessage;
use App\Modules\Agent\Conversation\Models\PendingAction;
use App\Modules\Agent\Conversation\PendingActionService;
use App\Modules\Agent\Conversation\PendingActionStatus;
use App\Modules\Leads\Models\Lead;
use App\Modules\Listings\Models\Listing;
use App\Shared\Llm\LlmClient;
use App\Shared\Llm\LlmRequest;
use App\Shared\Llm\LlmResponse;
use App\Shared\Llm\StopReason;
use App\Shared\Llm\TextBlock;
use App\Shared\Llm\Usage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Two requests for one conversation really run in two processes here, so these tests commit and clean up after
// themselves instead of running in a rolled-back transaction (tests/Pest.php lists the directories that do).

// A killed run leaves committed rows behind, so the tables are emptied before a test as well as after it.
beforeEach(function () {
    $this->artisan('migrate')->assertSuccessful();
    DB::statement('TRUNCATE conversations, leads, listings, dealers RESTART IDENTITY CASCADE');
});

afterEach(function () {
    DB::statement('TRUNCATE conversations, leads, listings, dealers RESTART IDENTITY CASCADE');
});

/** A model that takes its time, after saying that the run reached it. */
function slowClient(string $enteredFile, int $micros, string $answer): LlmClient
{
    return new class($enteredFile, $micros, $answer) implements LlmClient
    {
        public function __construct(private string $file, private int $micros, private string $answer) {}

        public function chat(LlmRequest $request): LlmResponse
        {
            file_put_contents($this->file, 'in the loop');
            usleep($this->micros);

            return new LlmResponse([new TextBlock($this->answer)], StopReason::EndTurn, new Usage(1, 1), 'slow');
        }
    };
}

/** A pending action of the conversation, waiting for the user. */
function pendingLeadOf(Conversation $conversation): PendingAction
{
    $listing = Listing::factory()->create();

    return PendingAction::query()->create([
        'public_id' => Str::uuid()->toString(), 'conversation_id' => $conversation->id, 'type' => 'create_dealer_lead',
        'payload' => ['listing_id' => $listing->id, 'contact_name' => 'Jane Buyer', 'email' => 'jane@buyer.example', 'phone' => null, 'message' => null],
        'summary' => 's', 'status' => PendingActionStatus::Pending, 'expires_at' => now()->addMinutes(10),
    ]);
}

/** Runs a slow turn in a child process and returns its pid once it is inside the model call. */
function startSlowTurn(Conversation $conversation, string $entered, int $micros): int
{
    DB::disconnect(); // the child must not share the connection of the parent
    $pid = pcntl_fork();
    if ($pid === 0) {
        try {
            app()->instance(LlmClient::class, slowClient($entered, $micros, 'answer of the first'));
            app(ConversationService::class)->turn($conversation->public_id, 'question of the first', []);
        } finally {
            posix_kill(posix_getpid(), SIGKILL); // no shutdown handlers of the test runner in the child
        }
    }

    for ($i = 0; $i < 200 && ! file_exists($entered); $i++) {
        usleep(50_000);
    }
    expect(file_exists($entered))->toBeTrue('the first turn never reached the model');

    return $pid;
}

it('answers a second turn during a run with a busy error at once, and takes it after the run', function () {
    $conversation = Conversation::query()->create(['public_id' => Str::uuid()->toString()]);
    $entered = tempnam(sys_get_temp_dir(), 'turn');
    unlink($entered);
    $pid = startSlowTurn($conversation, $entered, 1_500_000);

    $started = microtime(true);
    app()->instance(LlmClient::class, slowClient($entered, 0, 'answer of the second'));
    $busy = null;
    try {
        app(ConversationService::class)->turn($conversation->public_id, 'question of the second', []);
    } catch (ConversationBusy $e) {
        $busy = $e;
    }
    $waited = microtime(true) - $started;
    expect($busy)->toBeInstanceOf(ConversationBusy::class)
        ->and($waited)->toBeLessThan(0.5)
        ->and(ConversationMessage::query()->where('conversation_id', $conversation->id)->count())->toBe(0);

    pcntl_waitpid($pid, $status);
    @unlink($entered);
    app(ConversationService::class)->turn($conversation->public_id, 'question of the second', []);

    $texts = ConversationMessage::query()->where('conversation_id', $conversation->id)->orderBy('position')->get()
        ->map(static fn (ConversationMessage $m): string => $m->toMessage()->content[0]->text)->all();
    expect($texts)->toBe(['question of the first', 'answer of the first', 'question of the second', 'answer of the second'])
        ->and(Conversation::query()->findOrFail($conversation->id)->busy_token)->toBeNull();
});

it('answers a confirmation and a decline during a run with a busy error at once, and takes them after the run', function () {
    $conversation = Conversation::query()->create(['public_id' => Str::uuid()->toString()]);
    $action = pendingLeadOf($conversation);
    $entered = tempnam(sys_get_temp_dir(), 'turn');
    unlink($entered);
    $pid = startSlowTurn($conversation, $entered, 1_500_000);

    $started = microtime(true);
    $errors = [];
    foreach (['confirm', 'decline'] as $call) {
        try {
            app(PendingActionService::class)->{$call}($conversation->public_id, $action->public_id);
        } catch (ConversationBusy $e) {
            $errors[] = $call;
        }
    }
    $waited = microtime(true) - $started;
    expect($errors)->toBe(['confirm', 'decline'])
        ->and($waited)->toBeLessThan(0.5)
        ->and(Lead::query()->count())->toBe(0)
        ->and(PendingAction::query()->findOrFail($action->id)->status)->toBe(PendingActionStatus::Pending);

    pcntl_waitpid($pid, $status);
    @unlink($entered);
    $confirmed = app(PendingActionService::class)->confirm($conversation->public_id, $action->public_id);

    expect($confirmed->status)->toBe(PendingActionStatus::Confirmed)->and(Lead::query()->count())->toBe(1);
});

it('lets another request take over once the busy mark expired, and does not store the late turn', function () {
    $conversation = Conversation::query()->create(['public_id' => Str::uuid()->toString()]);
    $calls = 0;
    // The first run is slow: while it is in the model call, its mark expires and a second turn takes the conversation.
    app()->instance(LlmClient::class, new class($conversation, $calls) implements LlmClient
    {
        public function __construct(private Conversation $conversation, private int &$calls) {}

        public function chat(LlmRequest $request): LlmResponse
        {
            if (++$this->calls === 1) {
                Conversation::query()->whereKey($this->conversation->id)->update(['busy_until' => now()->subSecond()]);
                app(ConversationService::class)->turn($this->conversation->public_id, 'question of the second', []);
            }

            return new LlmResponse([new TextBlock($this->calls === 1 ? 'answer of the late one' : 'answer of the second')], StopReason::EndTurn, new Usage(1, 1), 'slow');
        }
    });

    $late = null;
    try {
        app(ConversationService::class)->turn($conversation->public_id, 'question of the first', []);
    } catch (ConversationBusy $e) {
        $late = $e;
    }

    $texts = ConversationMessage::query()->where('conversation_id', $conversation->id)->orderBy('position')->get()
        ->map(static fn (ConversationMessage $m): string => $m->toMessage()->content[0]->text)->all();
    expect($late)->toBeInstanceOf(ConversationBusy::class)
        ->and($late?->getMessage())->toContain('taken over')
        ->and($texts)->toBe(['question of the second', 'answer of the second'])
        ->and(Conversation::query()->findOrFail($conversation->id)->busy_token)->toBeNull();
});

it('clears the busy mark when the run throws', function () {
    $conversation = Conversation::query()->create(['public_id' => Str::uuid()->toString()]);
    // The loop turns an exception of the client into a stop cause, so make the storing fail instead.
    ConversationMessage::creating(function () {
        throw new RuntimeException('disk full');
    });

    expect(fn () => app(ConversationService::class)->turn($conversation->public_id, 'hello', []))->toThrow(RuntimeException::class, 'disk full')
        ->and(Conversation::query()->findOrFail($conversation->id)->busy_token)->toBeNull()
        ->and(Conversation::query()->findOrFail($conversation->id)->busy_until)->toBeNull();
});

it('holds no database transaction while the model is asked', function () {
    $conversation = Conversation::query()->create(['public_id' => Str::uuid()->toString()]);
    $levels = [];
    app()->instance(LlmClient::class, new class($levels) implements LlmClient
    {
        /** @param  list<int>  $levels */
        public function __construct(private array &$levels) {}

        public function chat(LlmRequest $request): LlmResponse
        {
            $this->levels[] = DB::transactionLevel();

            return new LlmResponse([new TextBlock('ok')], StopReason::EndTurn, new Usage(1, 1), 'slow');
        }
    });

    app(ConversationService::class)->turn($conversation->public_id, 'hello', []);

    expect($levels)->toBe([0]);
});
