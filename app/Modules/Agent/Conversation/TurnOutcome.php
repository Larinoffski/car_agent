<?php

namespace App\Modules\Agent\Conversation;

use App\Modules\Agent\Loop\AgentResult;

/**
 * What a turn gives back to its caller.
 */
final readonly class TurnOutcome
{
    public function __construct(
        public string $conversationId,
        public AgentResult $result,
    ) {}
}
