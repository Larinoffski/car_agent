<?php

namespace App\Shared\Llm;

use Illuminate\Support\Facades\DB;

/**
 * What the traced calls of a conversation have cost so far, read from `llm_calls` (ADR 0066). Rows are written per
 * attempt as it happens, so a run still in progress, a failed one and a thrown one are all in the sum.
 */
final class LlmCostLedger
{
    /**
     * @return array{cost_micros: int, unpriced_tokens: int} The summed cost of the priced calls in micro-units, and the
     *                                                       tokens of the calls whose model has no price (their cost is unknown, not zero).
     */
    public function spent(int $conversationId): array
    {
        /** @var object{cost: numeric-string|int, unpriced: numeric-string|int}|null $row */
        $row = DB::table('llm_calls')
            ->where('conversation_id', $conversationId)
            ->selectRaw('coalesce(sum(cost_micros), 0) as cost, coalesce(sum(case when cost_micros is null then input_tokens + output_tokens else 0 end), 0) as unpriced')
            ->first();

        return ['cost_micros' => (int) ($row->cost ?? 0), 'unpriced_tokens' => (int) ($row->unpriced ?? 0)];
    }
}
