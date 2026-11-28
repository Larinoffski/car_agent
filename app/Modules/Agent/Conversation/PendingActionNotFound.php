<?php

namespace App\Modules\Agent\Conversation;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * The conversation has no action with this id: unknown, malformed, or an action of another conversation. One answer
 * for all three.
 */
final class PendingActionNotFound extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Action not found.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 404);
    }
}
