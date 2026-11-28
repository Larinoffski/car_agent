<?php

namespace App\Modules\Agent\Conversation\Models;

use App\Modules\Agent\Conversation\MessageCodec;
use App\Shared\Llm\Message;
use App\Shared\Llm\Role;
use Illuminate\Database\Eloquent\Model;

/**
 * A message of the transcript, in the order the model saw it. `content` is the JSON of MessageCodec, kept as the
 * string it was written as, so a replay is exact.
 *
 * @property int $id
 * @property int $conversation_id
 * @property int|null $turn_id
 * @property int $position From 1, unique within the conversation.
 * @property string $role
 * @property string $content
 */
class ConversationMessage extends Model
{
    protected $fillable = ['conversation_id', 'turn_id', 'position', 'role', 'content'];

    public function toMessage(): Message
    {
        return MessageCodec::decode(Role::from($this->role), $this->content);
    }
}
