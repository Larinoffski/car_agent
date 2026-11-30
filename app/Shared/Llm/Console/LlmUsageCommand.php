<?php

namespace App\Shared\Llm\Console;

use App\Modules\Agent\Conversation\Models\Conversation;
use App\Shared\Llm\Percentile;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reads `llm_calls` (ADR 0064): per model and purpose, the number of calls (every attempt is one), failed attempts and
 * their share, tokens, cost in integer micro-units, calls whose model has no price (their cost is not in the sum), the
 * share of attempts on the fallback model and the p50 and p95 latency (nearest rank). The output depends only on the data.
 */
class LlmUsageCommand extends Command
{
    protected $signature = 'llm:usage
        {--since= : Only calls from this time on, anything Carbon reads: 2026-11-20, "2 days ago"}
        {--conversation= : Only the calls of the conversation with this public id}';

    protected $description = 'Report model calls, errors, tokens, cost, fallback share and latency by model and purpose';

    public function handle(): int
    {
        $query = DB::table('llm_calls')->select(['model', 'purpose', 'input_tokens', 'output_tokens', 'cost_micros', 'latency_ms', 'is_fallback', 'error_class']);

        $since = $this->option('since');
        if (is_string($since) && $since !== '') {
            try {
                $query->where('created_at', '>=', CarbonImmutable::parse($since));
            } catch (Throwable) {
                $this->error("--since is not a date or time: {$since}");

                return self::FAILURE;
            }
        }

        $conversation = $this->option('conversation');
        if (is_string($conversation) && $conversation !== '') {
            $id = Str::isUuid($conversation) ? Conversation::query()->where('public_id', $conversation)->value('id') : null;
            if (! is_int($id)) {
                $this->error("No conversation with the public id: {$conversation}");

                return self::FAILURE;
            }
            $query->where('conversation_id', $id);
        }

        /** @var array<string, LlmUsageGroup> $groups */
        $groups = [];
        $total = new LlmUsageGroup('total', '');
        /** @var object{model: string, purpose: string, input_tokens: int, output_tokens: int, cost_micros: int|null, latency_ms: int, is_fallback: bool, error_class: string|null} $row */
        foreach ($query->orderBy('id')->cursor() as $row) {
            $group = $groups[$row->model.'|'.$row->purpose] ??= new LlmUsageGroup($row->model, $row->purpose);
            foreach ([$group, $total] as $target) {
                $target->add($row->error_class, $row->input_tokens, $row->output_tokens, $row->cost_micros, (bool) $row->is_fallback, $row->latency_ms);
            }
        }

        if ($groups === []) {
            $this->info('No model calls in the selection.');

            return self::SUCCESS;
        }

        ksort($groups);
        $this->table(
            ['Model', 'Purpose', 'Calls', 'Errors', 'Error %', 'Input tokens', 'Output tokens', 'Cost (micro-units)', 'Unpriced calls', 'Fallback %', 'p50 ms', 'p95 ms'],
            array_map(self::cells(...), [...array_values($groups), $total]),
        );

        return self::SUCCESS;
    }

    /** @return list<string|int> */
    private static function cells(LlmUsageGroup $g): array
    {
        return [
            $g->model, $g->purpose, $g->calls, $g->errors, self::percent($g->errors, $g->calls),
            $g->inputTokens, $g->outputTokens, $g->costMicros, $g->unpriced, self::percent($g->fallbacks, $g->calls),
            Percentile::nearestRank($g->latencies, 50) ?? 0, Percentile::nearestRank($g->latencies, 95) ?? 0,
        ];
    }

    private static function percent(int $part, int $whole): string
    {
        return number_format(100 * $part / $whole, 1, '.', '');
    }
}
