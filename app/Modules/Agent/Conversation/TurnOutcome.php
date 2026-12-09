<?php

namespace App\Modules\Agent\Conversation;

use App\Modules\Agent\Conversation\Models\PendingAction;
use App\Modules\Agent\Loop\AgentResult;

/**
 * What a turn gives back to its caller.
 */
final readonly class TurnOutcome
{
    public function __construct(
        public string $conversationId,
        public AgentResult $result,
        public ?PendingAction $pendingAction = null,
    ) {}
}
