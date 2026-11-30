<?php

use App\Modules\Agent\Conversation\Models\Conversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/** @param  array<string, mixed>  $overrides */
function usageRow(string $model, string $purpose, int $latency, array $overrides = []): void
{
    DB::table('llm_calls')->insert([
        'purpose' => $purpose, 'provider' => 'fake', 'model' => $model, 'attempt' => 1, 'input_tokens' => 100, 'output_tokens' => 10,
        'cost_micros' => 1000, 'latency_ms' => $latency, 'created_at' => '2026-11-20 12:00:00', ...$overrides,
    ]);
}

/**
 * The cells of the table the command printed, row by row (the first row is the header).
 *
 * @return list<list<string>>
 */
function usageTable(string $options = ''): array
{
    Artisan::call('llm:usage'.($options === '' ? '' : ' '.$options));
    $rows = [];
    foreach (explode("\n", Artisan::output()) as $line) {
        if (str_starts_with($line, '|')) {
            $rows[] = array_map('trim', explode('|', trim($line, '|')));
        }
    }

    return $rows;
}

function seedUsage(): void
{
    // m1 / agent: 4 calls, one failed, one on the fallback, latencies 100..400
    usageRow('m1', 'agent', 100);
    usageRow('m1', 'agent', 200);
    usageRow('m1', 'agent', 300, ['error_class' => 'LlmServerError', 'cost_micros' => 0, 'input_tokens' => 0, 'output_tokens' => 0]);
    usageRow('m1', 'agent', 400, ['is_fallback' => true, 'attempt' => 4]);
    // m1 / judge: one call; m2 / agent: two calls, one without a price
    usageRow('m1', 'judge', 50);
    usageRow('m2', 'agent', 10);
    usageRow('m2', 'agent', 30, ['cost_micros' => null]);
}

it('prints calls, errors, tokens, cost, fallback share and latency percentiles by model and purpose', function () {
    seedUsage();

    expect(usageTable())->toBe([
        ['Model', 'Purpose', 'Calls', 'Errors', 'Error %', 'Input tokens', 'Output tokens', 'Cost (micro-units)', 'Unpriced calls', 'Fallback %', 'p50 ms', 'p95 ms'],
        ['m1', 'agent', '4', '1', '25.0', '300', '30', '3000', '0', '25.0', '200', '400'],
        ['m1', 'judge', '1', '0', '0.0', '100', '10', '1000', '0', '0.0', '50', '50'],
        ['m2', 'agent', '2', '0', '0.0', '200', '20', '1000', '1', '0.0', '10', '30'],
        ['total', '', '7', '1', '14.3', '600', '60', '5000', '1', '14.3', '100', '400'],
    ]);
});

it('prints the same output twice for the same data', function () {
    seedUsage();

    expect(usageTable())->toBe(usageTable());
});

it('counts only the calls since a time', function () {
    usageRow('m1', 'agent', 100, ['created_at' => '2026-11-01 00:00:00']);
    usageRow('m1', 'agent', 200, ['created_at' => '2026-11-25 00:00:00']);

    $table = usageTable('--since="2026-11-10"');

    expect($table[1][2])->toBe('1')->and($table[1][10])->toBe('200');
});

it('counts only the calls of one conversation, by its public id', function () {
    $mine = Conversation::query()->create(['public_id' => (string) Str::uuid()]);
    $other = Conversation::query()->create(['public_id' => (string) Str::uuid()]);
    usageRow('m1', 'agent', 100, ['conversation_id' => $mine->id]);
    usageRow('m1', 'agent', 900, ['conversation_id' => $other->id]);
    usageRow('m1', 'agent', 900);

    $table = usageTable('--conversation='.$mine->public_id);

    expect($table[1][2])->toBe('1')->and($table[1][10])->toBe('100');
});

it('says so when there is nothing to report, and rejects a bad option', function () {
    $this->artisan('llm:usage')->expectsOutputToContain('No model calls')->assertSuccessful();
    $this->artisan('llm:usage --since=not-a-date')->assertFailed();
    $this->artisan('llm:usage --conversation=nope')->assertFailed();
});
