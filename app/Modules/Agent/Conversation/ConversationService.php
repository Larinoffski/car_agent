<?php

namespace App\Modules\Agent\Conversation;

use App\Modules\Agent\Answer\PriorGrounding;
use App\Modules\Agent\Conversation\Models\Conversation;
use App\Modules\Agent\Conversation\Models\ConversationMessage;
use App\Modules\Agent\Conversation\Models\ConversationToolCall;
use App\Modules\Agent\Conversation\Models\ConversationTurn;
use App\Modules\Agent\Loop\AgentLoop;
use App\Modules\Agent\Loop\AgentResult;
use App\Shared\Llm\LlmTraceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A conversation turn: load the history, run the agent, store what the run produced (ADR 0057).
 *
 * No transaction is open while the model is asked. A turn is two short transactions around the run: the first locks
 * the conversation row, refuses if the conversation is busy and marks it busy with a token of its own; the second
 * locks the row again, checks that the mark is still its own and stores the turn. A request that finds the mark gets
 * ConversationBusy at once instead of waiting. A mark expires after `agent.chat.busy_ceiling_seconds`, so a crashed
 * process does not hold the conversation for good; a turn that finishes after another one took over is not stored.
 * A run that failed (provider error, a limit) is a result like any other and is stored with its stop cause; an
 * exception, a bug, stores nothing and clears the mark. A conversation whose traced calls reached the cost ceiling is refused
 * before the mark is set (ConversationCostLimitReached, 403).
 */
final readonly class ConversationService
{
    public function __construct(private AgentLoop $loop, private PendingActionService $actions, private LlmTraceContext $trace, private ConversationCostGuard $cost) {}

    /**
     * @param  string|null  $conversationId  The public id; null starts a new conversation.
     * @param  list<string>  $allowedTools
     *
     * @throws ConversationNotFound When the id is given and names no conversation.
     * @throws ValidationException When the conversation already holds `agent.chat.max_turns` turns.
     * @throws ConversationCostLimitReached When the conversation has used up its cost allowance (ADR 0066).
     * @throws ConversationBusy When a turn of the conversation is running, or this one was taken over before it finished.
     */
    public function turn(?string $conversationId, string $message, array $allowedTools): TurnOutcome
    {
        [$conversation, $token, $history, $prior, $position] = DB::transaction(function () use ($conversationId): array {
            $conversation = $conversationId === null
                ? Conversation::query()->create(['public_id' => Str::uuid()->toString()])->markLogContext()
                : Conversation::lockedByPublicId($conversationId);
            if ($conversation->isBusy()) {
                throw ConversationBusy::running();
            }
            // Every turn sends the stored history to the model and reads all tool calls, so a conversation is bounded.
            $turns = $conversation->turns()->count();
            if ($turns >= config()->integer('agent.chat.max_turns')) {
                throw ValidationException::withMessages(['conversation_id' => 'This conversation has reached its maximum number of turns. Start a new conversation.']);
            }
            // Before the mark and before any model call: a conversation at its ceiling is refused for free.
            if ($this->cost->reached($conversation->id)) {
                throw ConversationCostLimitReached::reached();
            }
            $token = $conversation->markBusy();

            $history = (new HistoryWindow(config()->integer('agent.chat.history_max_chars')))
                ->fit(array_values($conversation->messages()->get()->map(static fn (ConversationMessage $m) => $m->toMessage())->all()));
            // What the user wrote is taken from the stored turns, not from the transcript: no tool result or notice in it.
            $prior = PriorGrounding::fromToolCalls(array_values($conversation->toolCalls()->get()->map(static fn (ConversationToolCall $c) => $c->toToolCall())->all()))
                ->with(new PriorGrounding(userTexts: array_values($conversation->turns()->get()->map(static fn (ConversationTurn $t): string => $t->user_message)->all())));

            return [$conversation, $token, $history, $prior, $turns + 1];
        });

        // The traces of this run carry the conversation and the turn; a row is written per attempt, as it happens.
        $this->trace->conversationId = $conversation->id;
        $this->trace->turnPosition = $position;

        try {
            $result = $this->loop->run($message, $history, $allowedTools, $prior);

            return DB::transaction(function () use ($conversation, $token, $message, $result): TurnOutcome {
                $locked = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
                if ($locked->busy_token !== $token) {
                    throw ConversationBusy::takenOver();
                }

                $this->store($locked, $message, $result);

                // A proposal is stored, never carried out; the last one of the run is the one that stays pending.
                foreach ($result->toolCalls as $call) {
                    if ($call->result->pendingAction !== null && ! $call->result->isError) {
                        $this->actions->propose($locked, $call->result->pendingAction);
                    }
                }
                Conversation::release($locked->id, $token);

                return new TurnOutcome($locked->public_id, $result, $this->actions->current($locked));
            });
        } catch (Throwable $e) {
            // Whatever went wrong, the next request must not wait for the ceiling. The cost of a run that threw is
            // recorded all the same: `llm_calls` has a row per attempt, written when the attempt ended.
            Conversation::release($conversation->id, $token);

            throw $e;
        } finally {
            $this->trace->conversationId = null;
            $this->trace->turnPosition = null;
        }
    }

    private function store(Conversation $conversation, string $userMessage, AgentResult $result): void
    {
        // Positions are taken now, under the lock, from what is stored: the history that the run saw may have moved.
        $lastMessage = $conversation->nextMessagePosition() - 1;
        $lastCall = $conversation->lastToolCallPosition();
        $turn = ConversationTurn::query()->create([
            'conversation_id' => $conversation->id,
            'position' => $conversation->turns()->count() + 1,
            'user_message' => $userMessage,
            'answer' => [
                'answer' => $result->answer->answer,
                'listing_ids' => $result->answer->listingIds,
                'citations' => array_map(CitationCodec::toArray(...), $result->answer->citations),
                'follow_up_questions' => $result->answer->followUpQuestions,
            ],
            'stop_cause' => $result->stopCause,
            'steps' => $result->steps,
            'input_tokens' => $result->usage->inputTokens,
            'output_tokens' => $result->usage->outputTokens,
        ]);

        foreach ($result->transcript as $i => $message) {
            ConversationMessage::query()->create([
                'conversation_id' => $conversation->id,
                'turn_id' => $turn->id,
                'position' => $lastMessage + $i + 1,
                'role' => $message->role->value,
                'content' => MessageCodec::encode($message),
            ]);
        }

        foreach ($result->toolCalls as $i => $call) {
            ConversationToolCall::query()->create([
                'conversation_id' => $conversation->id,
                'turn_id' => $turn->id,
                'position' => $lastCall + $i + 1,
                ...ConversationToolCall::attributesOf($call),
            ]);
        }
    }
}
