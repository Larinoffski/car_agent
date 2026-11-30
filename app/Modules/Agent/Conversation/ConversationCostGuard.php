<?php

namespace App\Modules\Agent\Conversation;

use App\Shared\Llm\LlmCostLedger;

/**
 * Whether a conversation has used up its allowance (ADR 0066): the summed cost of its traced calls has reached
 * `llm.limits.conversation_cost_micros`, or the calls whose model has no price have reached
 * `llm.limits.conversation_unpriced_tokens` tokens. The second rule is there so that a model missing from the price
 * table cannot bypass the first: its calls have no cost, so they are limited by size instead.
 */
final readonly class ConversationCostGuard
{
    public function __construct(private LlmCostLedger $ledger) {}

    public function reached(int $conversationId): bool
    {
        $spent = $this->ledger->spent($conversationId);

        return $spent['cost_micros'] >= config()->integer('llm.limits.conversation_cost_micros')
            || $spent['unpriced_tokens'] >= config()->integer('llm.limits.conversation_unpriced_tokens');
    }
}
