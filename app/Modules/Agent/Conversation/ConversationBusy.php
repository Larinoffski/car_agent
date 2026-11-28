<?php

namespace App\Modules\Agent\Conversation;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * The request cannot proceed now, and nothing was changed: a turn of the conversation is running, or this request's own
 * turn was taken over by another one after the busy mark expired and so was not stored (ADR 0057). The answer is an
 * immediate 409 with `Retry-After`; the client sends the request again.
 */
final class ConversationBusy extends RuntimeException
{
    public static function running(): self
    {
        return new self('A turn of this conversation is still running. Try again in a moment.');
    }

    public static function takenOver(): self
    {
        return new self('This turn took too long and the conversation was taken over by another request, so the answer was not saved. Send the message again.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 409, ['Retry-After' => (string) config()->integer('agent.chat.busy_retry_after_seconds')]);
    }
}
