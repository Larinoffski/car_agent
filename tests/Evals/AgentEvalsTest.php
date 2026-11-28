<?php

use App\Modules\Agent\Loop\SystemPrompt;
use Tests\Evals\Support\EvalCase;
use Tests\Evals\Support\EvalRunner;
use Tests\Evals\Support\EvalWorldSeeder;
use Tests\Evals\Support\Expectations;

// What these evals show and what they do not: docs/agent.md. In short: with the recorded turns of tests/Fixtures/llm
// they check the loop, the tools, the validation, the limits and the grounding against scripted model behaviour. They do
// not measure a model. The prompt version is in the name of every case, so a report says which prompt it ran against.

dataset('agent eval cases', function () {
    foreach (EvalCase::all() as $case) {
        yield '['.SystemPrompt::VERSION.'] '.$case->id => [$case];
    }
});

it('meets the expectations of the case', function (EvalCase $case) {
    $world = EvalWorldSeeder::seed();

    $failures = [];
    foreach (EvalRunner::steps($case, $world) as $i => $step) {
        foreach (Expectations::failures($case, $step['result'], $world, $step['expect']) as $failure) {
            $failures[] = ($i === 0 ? '' : "follow-up {$i}: ").$failure;
        }
    }

    expect($failures)->toBe([], $case->description);
})->with('agent eval cases');
