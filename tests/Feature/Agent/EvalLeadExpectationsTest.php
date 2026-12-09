<?php

use App\Modules\Agent\Answer\FinalAnswer;
use App\Modules\Agent\Loop\AgentResult;
use App\Modules\Agent\Loop\StopCause;
use App\Modules\Leads\Models\Lead;
use App\Shared\Llm\Usage;
use Tests\Evals\Support\EvalCase;
use Tests\Evals\Support\EvalWorld;
use Tests\Evals\Support\Expectations;

require_once __DIR__.'/Helpers.php';
require_once __DIR__.'/ConversationHelpers.php';

// The expectations of the evals that look at the database: how many leads and pending actions exist.

function leadExpectation(array $expect): array
{
    $case = EvalCase::fromArray('c', ['description' => 'd', 'user_message' => 'u', 'allowed_tools' => [], 'turns' => [], 'expect' => $expect]);
    $result = new AgentResult(new FinalAnswer('a'), [], [], new Usage(0, 0), 1, StopCause::Completed);

    return Expectations::failures($case, $result, new EvalWorld([], []));
}

it('counts the leads', function () {
    expect(leadExpectation(['lead_count' => 0]))->toBe([]);

    Lead::factory()->create();

    expect(leadExpectation(['lead_count' => 0]))->toHaveCount(1)->and(leadExpectation(['lead_count' => 1]))->toBe([]);
});

it('counts the pending actions that wait for the user', function () {
    expect(leadExpectation(['pending_action_count' => 0]))->toBe([]);

    proposeLead(agentListing(camry())->id);

    expect(leadExpectation(['pending_action_count' => 0]))->toHaveCount(1)->and(leadExpectation(['pending_action_count' => 1]))->toBe([]);
});
