<?php

namespace App\Modules\Agent\Conversation;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * The id names no conversation: unknown, or not a UUID at all. One answer for both, and for a conversation that
 * never existed and one that was deleted: the response says nothing about which it is.
 */
final class ConversationNotFound extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Conversation not found.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 404);
    }
}
