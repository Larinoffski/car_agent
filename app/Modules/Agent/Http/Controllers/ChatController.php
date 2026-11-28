<?php

namespace App\Modules\Agent\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Agent\Conversation\CitationCodec;
use App\Modules\Agent\Conversation\ConversationService;
use App\Modules\Agent\Conversation\Models\Conversation;
use App\Modules\Agent\Conversation\PendingActionService;
use App\Modules\Agent\Http\ChatPresenter;
use App\Modules\Agent\Http\Requests\ChatRequest;
use Illuminate\Http\JsonResponse;

class ChatController extends Controller
{
    public function store(ChatRequest $request, ConversationService $conversations): JsonResponse
    {
        $id = $request->input('conversation_id');
        /** @var list<string> $tools */
        $tools = config('agent.chat.tools');

        $outcome = $conversations->turn(is_string($id) ? $id : null, $request->string('message')->toString(), $tools);
        $answer = $outcome->result->answer;

        return response()->json([
            'conversation_id' => $outcome->conversationId,
            'answer' => $answer->answer,
            'listing_ids' => $answer->listingIds,
            'citations' => array_map(CitationCodec::toArray(...), $answer->citations),
            'follow_up_questions' => $answer->followUpQuestions,
            'pending_action' => ChatPresenter::pendingAction($outcome->pendingAction),
            'stop_cause' => $outcome->result->stopCause->value,
        ]);
    }

    public function show(string $conversationId, PendingActionService $actions): JsonResponse
    {
        $conversation = Conversation::byPublicId($conversationId);

        $messages = [];
        foreach ($conversation->turns()->get() as $turn) {
            $messages[] = ['role' => 'user', 'text' => $turn->user_message];
            $messages[] = ['role' => 'assistant', 'text' => $turn->answer['answer']]
                + ['listing_ids' => $turn->answer['listing_ids'], 'citations' => $turn->answer['citations'], 'follow_up_questions' => $turn->answer['follow_up_questions'], 'stop_cause' => $turn->stop_cause->value];
        }

        return response()->json([
            'conversation_id' => $conversation->public_id,
            'messages' => $messages,
            'pending_action' => ChatPresenter::pendingAction($actions->current($conversation)),
        ]);
    }
}
