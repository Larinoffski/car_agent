<?php

namespace App\Shared\Llm\Console;

use App\Modules\Agent\Conversation\Models\Conversation;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reads `llm_calls` (ADR 0064): per model and purpose, the number of calls (every attempt is one), failed attempts and
 * their share, tokens, cost in integer micro-units, calls whose model has no price (their cost is not in the sum), the
 * share of attempts on the fallback model and the p50 and p95 latency (nearest rank). Everything is aggregated in one SQL
 * statement, so memory does not grow with the table. The output depends only on the data.
 */
class LlmUsageCommand extends Command
{
    protected $signature = 'llm:usage
        {--since= : Only calls from this time on, anything Carbon reads: 2026-11-20, "2 days ago"}
        {--conversation= : Only the calls of the conversation with this public id}';

    protected $description = 'Report model calls, errors, tokens, cost, fallback share and latency by model and purpose';

    public function handle(): int
    {
        $query = DB::table('llm_calls');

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

        // One statement, whatever the size of the table: the groups (model and purpose) and the total come from the
        // database, with the nearest-rank percentiles (percentile_disc) of the latency.
        /** @var list<object{model: string|null, purpose: string|null, calls: int|string, errors: int|string, input_tokens: int|string, output_tokens: int|string, cost_micros: int|string, unpriced: int|string, fallbacks: int|string, p50: int|string|null, p95: int|string|null}> $rows */
        $rows = $query
            ->selectRaw('model, purpose, count(*) as calls, count(error_class) as errors, coalesce(sum(input_tokens), 0) as input_tokens, coalesce(sum(output_tokens), 0) as output_tokens, coalesce(sum(cost_micros), 0) as cost_micros, count(*) filter (where cost_micros is null) as unpriced, count(*) filter (where is_fallback) as fallbacks, percentile_disc(0.5) within group (order by latency_ms) as p50, percentile_disc(0.95) within group (order by latency_ms) as p95')
            ->groupByRaw('grouping sets ((model, purpose), ())')
            ->get()
            ->all();

        /** @var array<string, LlmUsageGroup> $groups */
        $groups = [];
        $total = null;
        foreach ($rows as $row) {
            $group = new LlmUsageGroup(
                $row->model ?? 'total', $row->purpose ?? '', (int) $row->calls, (int) $row->errors, (int) $row->input_tokens, (int) $row->output_tokens,
                (int) $row->cost_micros, (int) $row->unpriced, (int) $row->fallbacks, (int) $row->p50, (int) $row->p95,
            );
            if ($row->model === null) {
                $total = $group;
            } else {
                $groups[$row->model.'|'.$row->purpose] = $group;
            }
        }

        if ($groups === [] || $total === null) {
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
            $g->p50, $g->p95,
        ];
    }

    private static function percent(int $part, int $whole): string
    {
        return number_format(100 * $part / $whole, 1, '.', '');
    }
}
