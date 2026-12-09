<?php

namespace App\Modules\Agent\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Agent\Conversation\Models\PendingAction;
use App\Modules\Agent\Conversation\PendingActionService;
use Illuminate\Http\JsonResponse;

/**
 * The user's decision about an action the assistant proposed. These two calls are the only way an action is carried
 * out (ADR 0058): nothing the model or a chat message says reaches them.
 */
class ChatActionController extends Controller
{
    public function confirm(string $conversationId, string $actionId, PendingActionService $actions): JsonResponse
    {
        return $this->result($actions->confirm($conversationId, $actionId));
    }

    public function decline(string $conversationId, string $actionId, PendingActionService $actions): JsonResponse
    {
        return $this->result($actions->decline($conversationId, $actionId));
    }

    private function result(PendingAction $action): JsonResponse
    {
        return response()->json([
            'id' => $action->public_id,
            'type' => $action->type,
            'status' => $action->status->value,
            'lead_id' => $action->lead_id,
        ]);
    }
}
