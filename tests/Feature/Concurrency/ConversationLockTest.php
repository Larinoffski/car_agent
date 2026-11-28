<?php

use App\Modules\Agent\Conversation\ConversationService;
use App\Modules\Agent\Conversation\Models\Conversation;
use App\Modules\Agent\Conversation\Models\ConversationMessage;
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

beforeEach(function () {
    $this->artisan('migrate')->assertSuccessful();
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

it('runs two turns of one conversation one after the other, never interleaved', function () {
    $conversation = Conversation::query()->create(['public_id' => Str::uuid()->toString()]);
    $entered = tempnam(sys_get_temp_dir(), 'turn');
    unlink($entered);

    DB::disconnect(); // the child must not share the connection of the parent
    $pid = pcntl_fork();
    if ($pid === 0) {
        try {
            app()->instance(LlmClient::class, slowClient($entered, 1_500_000, 'answer of the first'));
            app(ConversationService::class)->turn($conversation->public_id, 'question of the first', []);
        } finally {
            posix_kill(posix_getpid(), SIGKILL); // no shutdown handlers of the test runner in the child
        }
    }

    for ($i = 0; $i < 200 && ! file_exists($entered); $i++) {
        usleep(50_000);
    }
    expect(file_exists($entered))->toBeTrue('the first turn never reached the model');

    $started = microtime(true);
    app()->instance(LlmClient::class, slowClient($entered, 0, 'answer of the second'));
    app(ConversationService::class)->turn($conversation->public_id, 'question of the second', []);
    $waited = microtime(true) - $started;
    pcntl_waitpid($pid, $status);
    @unlink($entered);

    $texts = ConversationMessage::query()->where('conversation_id', $conversation->id)->orderBy('position')->get()
        ->map(static fn (ConversationMessage $m): string => $m->toMessage()->content[0]->text)->all();

    expect($waited)->toBeGreaterThan(0.5)
        ->and($texts)->toBe(['question of the first', 'answer of the first', 'question of the second', 'answer of the second']);
});
