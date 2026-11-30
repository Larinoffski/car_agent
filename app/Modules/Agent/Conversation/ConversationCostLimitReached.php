<?php

namespace App\Modules\Agent\Conversation;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A turn was refused because the conversation has already used its cost allowance (ADR 0066). Nothing was run and nothing
 * was stored. The answer is 403 with `code: conversation_cost_limit`: it is not a rate limit (waiting does not help)
 * and not a validation error; the client starts a new conversation.
 */
final class ConversationCostLimitReached extends RuntimeException
{
    public const string CODE = 'conversation_cost_limit';

    public static function reached(): self
    {
        return new self('This conversation has reached its cost limit. Start a new conversation.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => self::CODE], 403);
    }
}
