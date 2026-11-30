<?php

use App\Modules\Agent\Judge\AnswerJudge;
use App\Modules\Agent\Judge\InvalidVerdict;
use App\Shared\Llm\FakeLlmClient;
use Illuminate\Support\Facades\DB;
use Tests\Evals\Support\TurnCodec;

// LLM-as-judge evals (ADR 0067). THEY PROVE THE PLUMBING ONLY: the verdicts are recorded fixtures in tests/Fixtures/judge,
// so each case shows that a verdict is read, validated and turned into pass, fail or error. No model has scored an answer
// here, and the rubric in the fixtures is untested against a model.

dataset('judge eval cases', function () {
    $files = glob(dirname(__DIR__).'/Fixtures/judge/*.json') ?: [];
    sort($files);
    foreach ($files as $file) {
        /** @var array<string, mixed> $case */
        $case = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        yield basename($file, '.json') => [$case];
    }
});

it('reads the recorded verdict as the case expects', function (array $case) {
    app(FakeLlmClient::class)->push(...array_map(static fn (array $turn) => TurnCodec::decode($turn), $case['turns']));

    try {
        $verdict = app(AnswerJudge::class)->judge($case['question'], $case['answer'], $case['rubric']);
        $outcome = $verdict->passes(config()->integer('agent.judge.pass_score')) ? 'pass' : 'fail';
    } catch (InvalidVerdict) {
        $outcome = 'error';
    }

    expect($outcome)->toBe($case['expect']['outcome'], $case['description'])
        ->and(DB::table('llm_calls')->pluck('purpose')->all())->toBe(['judge']);
})->with('judge eval cases');
