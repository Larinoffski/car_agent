<?php

namespace App\Modules\Agent\Loop;

use App\Modules\Agent\Answer\FinalAnswer;
use App\Modules\Agent\Answer\FinalAnswerSchema;
use App\Modules\Agent\Answer\Grounding;
use App\Modules\Agent\Answer\PriorGrounding;
use App\Modules\Agent\Conversation\ConversationCostGuard;
use App\Modules\Agent\Language\LanguageDetector;
use App\Modules\Agent\Tools\InputValidator;
use App\Modules\Agent\Tools\ToolExecutor;
use App\Modules\Agent\Tools\ToolRegistry;
use App\Modules\Agent\Tools\ToolResult;
use App\Shared\Llm\LlmClient;
use App\Shared\Llm\LlmClock;
use App\Shared\Llm\LlmErrorText;
use App\Shared\Llm\LlmRequest;
use App\Shared\Llm\LlmResponse;
use App\Shared\Llm\LlmTraceContext;
use App\Shared\Llm\Message;
use App\Shared\Llm\Role;
use App\Shared\Llm\StopReason;
use App\Shared\Llm\TextBlock;
use App\Shared\Llm\ToolResultBlock;
use App\Shared\Llm\ToolUseBlock;
use App\Shared\Translation\Language;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The agent loop (docs/agent.md, ADR 0053): ask the model; when it calls tools, run every call of the response in
 * order, answer them in one user message and ask again; stop when the model answers.
 *
 * The model answers by calling the terminal tool `final_answer` (a structured answer, validated and grounded in
 * code) or, when it just writes text, by ending its turn (the text becomes the answer, with no ids and no
 * citations). A limit (steps, tokens, wall clock), a cut-off call and a failing client end the run with their own
 * StopCause and a fallback answer. Nothing a model does makes `run` throw; only a caller's mistake does (an
 * allow-list that names a tool that does not exist). Two things beyond the limits of the run bound it: the retries of
 * the client fit inside `timeoutSeconds` (the deadline in the LlmTraceContext, ADR 0065), and a conversation that has
 * spent its cost allowance stops the run (StopCause::CostLimit, checked between calls like the other limits, ADR 0066).
 *
 * The loop keeps no state: everything a run accumulates lives in a RunState that dies with the run, so one instance
 * can serve many runs, in an Octane worker too.
 */
final readonly class AgentLoop
{
    public const string FALLBACK_ANSWER = 'Sorry, I could not finish answering this request. Please try again, or ask in other words.';

    private const string FALLBACK_ANSWER_FR = "Désolé, je n'ai pas pu terminer la réponse à cette demande. Réessayez ou reformulez votre question.";

    private const string FALLBACK_ANSWER_ES = 'Lo siento, no pude terminar de responder a esta solicitud. Inténtalo de nuevo o formula la pregunta de otra manera.';

    /** The fallback answer in a language: fixed text, the one thing the code writes in the user's language (the model writes the rest). */
    public static function fallbackAnswer(Language $language): string
    {
        return match ($language) {
            Language::En => self::FALLBACK_ANSWER,
            Language::Fr => self::FALLBACK_ANSWER_FR,
            Language::Es => self::FALLBACK_ANSWER_ES,
        };
    }

    public static function isFallbackAnswer(string $answer): bool
    {
        return in_array($answer, array_map(self::fallbackAnswer(...), Language::cases()), true);
    }

    public function __construct(
        private LlmClient $llm,
        private ToolRegistry $registry,
        private ToolExecutor $executor,
        private InputValidator $validator,
        private Grounding $grounding,
        private SystemPrompt $prompt,
        private AgentSettings $settings,
        private LoggerInterface $logger,
        private LlmTraceContext $trace,
        private LlmClock $clock,
        private ConversationCostGuard $cost,
    ) {}

    /**
     * @param  list<Message>  $history  Earlier messages of the conversation, oldest first; may be empty.
     * @param  list<string>  $allowedTools  The registry tools this run may use; `final_answer` is always available.
     * @param  PriorGrounding|null  $prior  The ids and citations that the tool calls behind `$history` returned. Without it, an id or citation of an earlier turn is stripped from the answer.
     */
    public function run(string $userMessage, array $history, array $allowedTools, ?PriorGrounding $prior = null): AgentResult
    {
        // The wall-clock limit also bounds the retries of the client: it will not start a wait that ends after it (ADR 0065).
        $this->trace->deadline = $this->clock->now() + $this->settings->timeoutSeconds;

        try {
            return $this->execute($userMessage, $history, $allowedTools, $prior);
        } finally {
            $this->trace->deadline = null;
        }
    }

    /**
     * @param  list<Message>  $history
     * @param  list<string>  $allowedTools
     */
    private function execute(string $userMessage, array $history, array $allowedTools, ?PriorGrounding $prior): AgentResult
    {
        $allowedTools = array_values(array_unique($allowedTools));
        $tools = [...$this->registry->definitions($allowedTools), FinalAnswerSchema::definition()];
        $system = $this->prompt->render();
        // The language of the user's message picks the language of the fallback answer (a heuristic, see LanguageDetector).
        $run = new RunState($history, LanguageDetector::detect($userMessage));
        $run->add(new Message(Role::User, [new TextBlock($userMessage)]));

        while (true) {
            try {
                $response = $this->llm->chat(new LlmRequest($this->settings->model, $system, $run->messages, $tools, $this->settings->maxOutputTokens));
            } catch (Throwable $e) {
                // Not the exception itself: its message and trace can carry text of the request (ADR 0064). The attempts are in `llm_calls`.
                $this->logger->error('The model client failed.', ['exception' => $e::class, 'error' => LlmErrorText::sanitise($e->getMessage())]);

                return $this->stopped($run, StopCause::ProviderError);
            }

            $run->steps++;
            $run->addUsage($response->usage);
            $run->add(new Message(Role::Assistant, $response->content));

            /** @var list<ToolUseBlock> $uses */
            $uses = array_values(array_filter($response->content, static fn (mixed $block): bool => $block instanceof ToolUseBlock));

            if ($response->stopReason === StopReason::MaxTokens) {
                // A call cut off by its output limit may hold half a tool input: nothing in it is run.
                return $this->stopped($run, StopCause::MaxTokens, $uses);
            }

            if ($uses === []) {
                return $this->answeredInText($run, $response);
            }

            $finalUse = $this->finalAnswerUse($uses);
            $finalErrors = $finalUse === null ? [] : $this->validator->errors(FinalAnswerSchema::schema(), $finalUse->input);
            if ($finalUse !== null && $finalErrors === []) {
                return $this->answered($run, $finalUse, $uses, $prior);
            }

            // The limits are checked before every tool is run, not once per response: a slow tool must not let the
            // rest of the response run past the wall clock. What is not run is answered as not run, in the same user
            // message, so the transcript stays well formed.
            $results = [];
            $executed = 0;
            $cause = null;
            foreach ($uses as $use) {
                if ($use->name === FinalAnswerSchema::TOOL_NAME) {
                    $this->logger->info('The model sent an invalid final answer.', ['errors' => $finalErrors]);
                    $results[] = $this->block($use->id, ToolResult::error('Invalid input for the tool ['.FinalAnswerSchema::TOOL_NAME.']: '.implode('; ', $finalErrors)));

                    continue;
                }

                $cause ??= $this->limitHit($run);
                if ($cause !== null) {
                    $results[] = $this->block($use->id, ToolResult::error("Not run: the run ended ({$cause->value})."));
                } elseif ($executed >= $this->settings->maxToolCallsPerStep) {
                    $results[] = $this->block($use->id, ToolResult::error("Not run: at most {$this->settings->maxToolCallsPerStep} tool calls are run per response. Ask for the rest in the next response."));
                } else {
                    $call = $this->executor->execute($use, $allowedTools, ($prior ?? new PriorGrounding)->with(PriorGrounding::fromToolCalls($run->toolCalls))->with(new PriorGrounding(userTexts: [$userMessage])));
                    $run->toolCalls[] = $call;
                    $results[] = $this->block($use->id, $call->result);
                    $executed++;
                }
            }
            $run->add(new Message(Role::User, $results));

            if (($cause ??= $this->limitHit($run)) !== null) {
                return $this->stopped($run, $cause);
            }
        }
    }

    private function limitHit(RunState $run): ?StopCause
    {
        return match (true) {
            $run->steps >= $this->settings->maxSteps => StopCause::StepLimit,
            $run->inputTokens + $run->outputTokens >= $this->settings->tokenBudget => StopCause::TokenBudget,
            $this->trace->conversationId !== null && $this->cost->reached($this->trace->conversationId) => StopCause::CostLimit,
            $run->elapsedSeconds() >= $this->settings->timeoutSeconds => StopCause::Timeout,
            default => null,
        };
    }

    /** @param  list<ToolUseBlock>  $uses */
    private function finalAnswerUse(array $uses): ?ToolUseBlock
    {
        foreach ($uses as $use) {
            if ($use->name === FinalAnswerSchema::TOOL_NAME) {
                return $use;
            }
        }

        return null;
    }

    /** @param  list<ToolUseBlock>  $uses */
    private function answered(RunState $run, ToolUseBlock $final, array $uses, ?PriorGrounding $prior): AgentResult
    {
        $grounded = $this->grounding->apply($final->input, $run->toolCalls, $prior);

        // Every tool use of the response is answered, so the transcript can be sent again: the answer is recorded,
        // the other calls of the response are not run.
        $run->add(new Message(Role::User, array_map(
            fn (ToolUseBlock $use): ToolResultBlock => $use === $final
                ? new ToolResultBlock($use->id, 'Answer recorded.')
                : $this->block($use->id, ToolResult::error('Not run: the answer was given in the same response.')),
            $uses,
        )));

        return $this->finished($run, StopCause::Completed, $grounded->answer, $grounded->violations);
    }

    private function answeredInText(RunState $run, LlmResponse $response): AgentResult
    {
        $text = trim(implode("\n", array_map(
            static fn (TextBlock $block): string => $block->text,
            array_values(array_filter($response->content, static fn (mixed $block): bool => $block instanceof TextBlock)),
        )));

        if ($text === '') {
            return $this->stopped($run, StopCause::EmptyResponse);
        }

        return $this->finished($run, StopCause::Completed, new FinalAnswer($text), [], plainText: true);
    }

    /**
     * Ends the run with the fallback answer. The tool uses of the last response that were not run are answered as
     * not run, so the transcript stays well formed.
     *
     * @param  list<ToolUseBlock>  $unanswered
     */
    private function stopped(RunState $run, StopCause $cause, array $unanswered = []): AgentResult
    {
        if ($unanswered !== []) {
            $run->add(new Message(Role::User, array_map(
                fn (ToolUseBlock $use): ToolResultBlock => $this->block($use->id, ToolResult::error("Not run: the run ended ({$cause->value}).")),
                $unanswered,
            )));
        }

        return $this->finished($run, $cause, new FinalAnswer(self::fallbackAnswer($run->language)), []);
    }

    /** @param  list<string>  $violations */
    private function finished(RunState $run, StopCause $cause, FinalAnswer $answer, array $violations, bool $plainText = false): AgentResult
    {
        $this->logger->info('Agent run finished.', [
            'stop_cause' => $cause->value,
            'steps' => $run->steps,
            'input_tokens' => $run->inputTokens,
            'output_tokens' => $run->outputTokens,
            'tools' => array_map(static fn ($call): string => $call->name, $run->toolCalls),
            'grounding_violations' => $violations,
            'duration_ms' => $run->elapsedMs(),
            'model' => $this->settings->model,
            'prompt_version' => SystemPrompt::VERSION,
        ]);

        return new AgentResult($answer, $run->transcript, $run->toolCalls, $run->usage(), $run->steps, $cause, $violations, $plainText);
    }

    private function block(string $toolUseId, ToolResult $result): ToolResultBlock
    {
        return new ToolResultBlock($toolUseId, $result->content, $result->isError);
    }
}
