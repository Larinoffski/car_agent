<?php

namespace Tests\Evals\Support;

use App\Modules\Agent\Conversation\ConversationService;
use App\Modules\Agent\Conversation\TurnOutcome;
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
    /**
     * The main turn of the case: through a stored conversation when the case says `persist`, through the bare loop
     * otherwise.
     */
    public static function run(EvalCase $case, EvalWorld $world): AgentResult
    {
        return self::steps($case, $world)[0]['result'];
    }

    /**
     * Every turn of the case, in order, with the expectations each is checked against: the main turn, then each
     * follow-up of the same conversation.
     *
     * @return non-empty-list<array{result: AgentResult, expect: array<string, mixed>}>
     */
    public static function steps(EvalCase $case, EvalWorld $world): array
    {
        foreach ($case->config as $key => $value) {
            config([$key => $value]);
        }

        if (! $case->persist) {
            return [['result' => self::bare($case, $world), 'expect' => $case->expect]];
        }

        $conversations = app(ConversationService::class);
        $outcome = self::turn($conversations, null, $case->userMessage, $case->turns, $case->allowedTools, $world);
        $steps = [['result' => $outcome->result, 'expect' => $case->expect]];
        foreach ($case->followups as $followup) {
            $outcome = self::turn($conversations, $outcome->conversationId, $followup['user_message'], $followup['turns'], $case->allowedTools, $world);
            $steps[] = ['result' => $outcome->result, 'expect' => $followup['expect']];
        }

        return $steps;
    }

    private static function bare(EvalCase $case, EvalWorld $world): AgentResult
    {
        self::script($case->turns, $world);

        $history = array_map(
            static fn (array $message): Message => new Message(
                $message['role'] === 'assistant' ? Role::Assistant : Role::User,
                [new TextBlock((string) Placeholders::resolve($message['text'], $world))],
            ),
            $case->history,
        );

        return app(AgentLoop::class)->run((string) Placeholders::resolve($case->userMessage, $world), $history, $case->allowedTools);
    }

    /**
     * @param  list<array<mixed>>  $turns
     * @param  list<string>  $allowedTools
     */
    private static function turn(ConversationService $conversations, ?string $conversationId, string $userMessage, array $turns, array $allowedTools, EvalWorld $world): TurnOutcome
    {
        self::script($turns, $world);

        return $conversations->turn($conversationId, (string) Placeholders::resolve($userMessage, $world), $allowedTools);
    }

    /**
     * With the fake provider the recorded turns are what the model says; with another provider they are skipped.
     *
     * @param  list<array<mixed>>  $turns
     */
    private static function script(array $turns, EvalWorld $world): void
    {
        if (config('llm.provider') === 'fake') {
            app(FakeLlmClient::class)->push(...array_map(
                static fn (array $turn) => TurnCodec::decode((array) Placeholders::resolve($turn, $world)),
                $turns,
            ));
        }
    }
}
