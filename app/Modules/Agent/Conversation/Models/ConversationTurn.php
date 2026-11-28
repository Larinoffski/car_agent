<?php

namespace App\Modules\Agent\Conversation\Models;

use App\Modules\Agent\Loop\StopCause;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One agent run of a conversation: the user's message, the grounded answer and what the run cost.
 *
 * @property int $id
 * @property int $conversation_id
 * @property int $position From 1, in the order of the conversation.
 * @property string $user_message
 * @property array{answer: string, listing_ids: list<int>, citations: list<array<string, mixed>>, follow_up_questions: list<string>} $answer
 * @property StopCause $stop_cause
 * @property int $steps
 * @property int $input_tokens
 * @property int $output_tokens
 * @property CarbonImmutable $created_at
 */
class ConversationTurn extends Model
{
    protected $fillable = ['conversation_id', 'position', 'user_message', 'answer', 'stop_cause', 'steps', 'input_tokens', 'output_tokens'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'answer' => 'array',
            'stop_cause' => StopCause::class,
            'created_at' => 'immutable_datetime',
        ];
    }
}
