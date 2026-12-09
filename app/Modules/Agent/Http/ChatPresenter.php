<?php

namespace App\Modules\Agent\Http;

use App\Modules\Agent\Conversation\Models\PendingAction;

/**
 * The shapes of the chat API that more than one endpoint returns.
 */
final class ChatPresenter
{
    /** @return array{id: string, type: string, summary: string, expires_at: string}|null */
    public static function pendingAction(?PendingAction $action): ?array
    {
        return $action === null ? null : [
            'id' => $action->public_id,
            'type' => $action->type,
            'summary' => $action->summary,
            'expires_at' => $action->expires_at->toIso8601String(),
        ];
    }
}
