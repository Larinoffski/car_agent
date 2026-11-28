<?php

namespace App\Modules\Agent\Conversation;

use App\Modules\Agent\Answer\PriorGrounding;
use App\Modules\Agent\Conversation\Models\Conversation;
use App\Modules\Agent\Conversation\Models\ConversationMessage;
use App\Modules\Agent\Conversation\Models\ConversationToolCall;
use App\Modules\Agent\Conversation\Models\ConversationTurn;
use App\Modules\Agent\Loop\AgentLoop;
use App\Modules\Agent\Loop\AgentResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A conversation turn: load the history, run the agent, store what the run produced (ADR 0057).
 *
 * The whole turn is one transaction that holds a row lock on the conversation, so two requests for the same
 * conversation run one after the other and their messages never interleave. The lock is held while the model is
 * asked, which bounds a conversation to one running turn; other conversations are not affected. A run that failed
 * (provider error, a limit) is a result like any other and is stored with its stop cause; an exception, a bug, rolls
 * the whole turn back, so nothing of it is left half stored.
 */
final readonly class ConversationService
{
    public function __construct(private AgentLoop $loop, private PendingActionService $actions) {}

    /**
     * @param  string|null  $conversationId  The public id; null starts a new conversation.
     * @param  list<string>  $allowedTools
     *
     * @throws ConversationNotFound When the id is given and names no conversation.
     */
    public function turn(?string $conversationId, string $message, array $allowedTools): TurnOutcome
    {
        return DB::transaction(function () use ($conversationId, $message, $allowedTools): TurnOutcome {
            $conversation = $conversationId === null
                ? Conversation::query()->create(['public_id' => Str::uuid()->toString()])
                : Conversation::lockedByPublicId($conversationId);

            $stored = $conversation->messages()->get();
            $history = (new HistoryWindow(config()->integer('agent.chat.history_max_chars')))
                ->fit(array_values($stored->map(static fn (ConversationMessage $m) => $m->toMessage())->all()));
            $calls = $conversation->toolCalls()->get();
            $prior = PriorGrounding::fromToolCalls(array_values($calls->map(static fn (ConversationToolCall $c) => $c->toToolCall())->all()));

            $result = $this->loop->run($message, $history, $allowedTools, $prior);

            $this->store($conversation, $message, $result, $stored->last()->position ?? 0, $calls->last()->position ?? 0);

            // A proposal is stored, never carried out; the last one of the run is the one that stays pending.
            foreach ($result->toolCalls as $call) {
                if ($call->result->pendingAction !== null && ! $call->result->isError) {
                    $this->actions->propose($conversation, $call->result->pendingAction);
                }
            }

            return new TurnOutcome($conversation->public_id, $result, $this->actions->current($conversation));
        });
    }

    private function store(Conversation $conversation, string $userMessage, AgentResult $result, int $lastMessage, int $lastCall): void
    {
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
