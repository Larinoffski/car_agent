<?php

use App\Modules\Agent\Answer\FinalAnswer;
use App\Modules\Agent\Loop\AgentResult;
use App\Modules\Agent\Loop\StopCause;
use App\Shared\Llm\Usage;
use Illuminate\Support\Facades\DB;
use Tests\Evals\Support\EvalCase;
use Tests\Evals\Support\EvalWorld;
use Tests\Evals\Support\Expectations;

// The expectations of the evals that look at the traces of the model calls (ADR 0064): how many attempts were made,
// how many failed, how many went to the fallback model.

function traceExpectation(array $expect): array
{
    $case = EvalCase::fromArray('c', ['description' => 'd', 'user_message' => 'u', 'allowed_tools' => [], 'turns' => [], 'expect' => $expect]);
    $result = new AgentResult(new FinalAnswer('a'), [], [], new Usage(0, 0), 1, StopCause::Completed);

    return Expectations::failures($case, $result, new EvalWorld([], []));
}

function traceAttempt(bool $failed, bool $fallback): void
{
    DB::table('llm_calls')->insert([
        'purpose' => 'agent', 'provider' => 'fake', 'model' => 'm', 'attempt' => 1, 'latency_ms' => 1,
        'is_fallback' => $fallback, 'error_class' => $failed ? 'LlmServerError' : null,
    ]);
}

it('counts the attempts, the failed ones and the fallback ones', function () {
    traceAttempt(true, false);
    traceAttempt(true, false);
    traceAttempt(false, true);

    expect(traceExpectation(['llm_call_count' => 3, 'llm_error_count' => 2, 'llm_fallback_count' => 1]))->toBe([])
        ->and(traceExpectation(['llm_call_count' => 2]))->toHaveCount(1)
        ->and(traceExpectation(['llm_error_count' => 0]))->toHaveCount(1)
        ->and(traceExpectation(['llm_fallback_count' => 0]))->toHaveCount(1);
});
