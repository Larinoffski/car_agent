<?php

namespace Tests\Evals\Support;

use App\Modules\Agent\Loop\AgentLoop;
use App\Modules\Agent\Loop\AgentResult;
use App\Shared\Llm\FakeLlmClient;
use App\Shared\Llm\Message;
use App\Shared\Llm\Role;
use App\Shared\Llm\TextBlock;

/**
 * Runs one case through the real loop and the real tools. With the fake LLM provider (the default) the model's side
 * is the recorded turns of the case, replayed in order. Intended, not existing: with any other provider the recorded
 * turns are skipped so that the configured client answers the same cases, checked by the same expectations. The
 * runner only reads the provider for that; the path has never run, because the real clients are stubs (docs/agent.md).
 */
final class EvalRunner
{
    public static function run(EvalCase $case, EvalWorld $world): AgentResult
    {
        foreach ($case->config as $key => $value) {
            config([$key => $value]);
        }

        if (config('llm.provider') === 'fake') {
            app(FakeLlmClient::class)->push(...array_map(
                static fn (array $turn) => TurnCodec::decode((array) Placeholders::resolve($turn, $world)),
                $case->turns,
            ));
        }

        $history = array_map(
            static fn (array $message): Message => new Message(
                $message['role'] === 'assistant' ? Role::Assistant : Role::User,
                [new TextBlock((string) Placeholders::resolve($message['text'], $world))],
            ),
            $case->history,
        );

        return app(AgentLoop::class)->run((string) Placeholders::resolve($case->userMessage, $world), $history, $case->allowedTools);
    }
}
