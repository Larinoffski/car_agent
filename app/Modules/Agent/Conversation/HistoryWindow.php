<?php

namespace App\Modules\Agent\Conversation;

use App\Shared\Llm\Message;
use App\Shared\Llm\Role;
use App\Shared\Llm\TextBlock;

/**
 * Bounds the history that goes to the model: the most recent messages whose JSON content (what is stored, see
 * MessageCodec) adds up to at most `$maxChars` characters. The window starts at a user message that holds text, which
 * is the start of a turn or an action outcome, never at a tool result, so a tool use is never separated from its
 * result. When even the newest such start does not fit, the history is empty.
 */
final readonly class HistoryWindow
{
    public function __construct(private int $maxChars) {}

    /**
     * @param  list<Message>  $messages  Oldest first.
     * @return list<Message> A tail of `$messages`.
     */
    public function fit(array $messages): array
    {
        $total = 0;
        $start = count($messages);

        for ($i = count($messages) - 1; $i >= 0; $i--) {
            $total += strlen(MessageCodec::encode($messages[$i]));
            if ($total > $this->maxChars) {
                break;
            }
            if (self::startsATurn($messages[$i])) {
                $start = $i;
            }
        }

        return array_slice($messages, $start);
    }

    private static function startsATurn(Message $message): bool
    {
        return $message->role === Role::User && $message->content[0] instanceof TextBlock;
    }
}
