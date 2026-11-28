<?php

namespace App\Modules\Agent\Conversation\Models;

use App\Modules\Agent\Conversation\CitationCodec;
use App\Modules\Agent\Tools\ToolCall;
use App\Modules\Agent\Tools\ToolResult;
use Illuminate\Database\Eloquent\Model;

/**
 * A tool call of the conversation as the model made it and as the tool answered. `input` holds what the model sent,
 * contact details of a lead proposal included: the transcript holds the same, and a replay needs it.
 *
 * @property int $id
 * @property int $conversation_id
 * @property int $turn_id
 * @property int $position From 1, unique within the conversation.
 * @property string $tool_use_id
 * @property string $name
 * @property array<string, mixed> $input
 * @property string $result_content The text the model received.
 * @property bool $is_error
 * @property list<int> $listing_ids
 * @property list<array{document_id: int, document_title: string, dealer_id: int, topic: string, chunk_position: int, start_offset: int, end_offset: int, content_hash: string}> $citations
 * @property int $duration_ms
 */
class ConversationToolCall extends Model
{
    protected $fillable = ['conversation_id', 'turn_id', 'position', 'tool_use_id', 'name', 'input', 'result_content', 'is_error', 'listing_ids', 'citations', 'duration_ms'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['input' => 'array', 'is_error' => 'boolean', 'listing_ids' => 'array', 'citations' => 'array'];
    }

    /** @return array<string, mixed> The attributes of a row for a call of a run. */
    public static function attributesOf(ToolCall $call): array
    {
        return [
            'tool_use_id' => $call->id,
            'name' => $call->name,
            'input' => $call->input,
            'result_content' => $call->result->content,
            'is_error' => $call->result->isError,
            'listing_ids' => $call->result->listingIds,
            'citations' => array_map(CitationCodec::toArray(...), $call->result->citations),
            'duration_ms' => $call->durationMs,
        ];
    }

    public function toToolCall(): ToolCall
    {
        return new ToolCall($this->tool_use_id, $this->name, $this->input, new ToolResult($this->result_content, $this->is_error, $this->listing_ids, array_map(CitationCodec::fromArray(...), $this->citations)), $this->duration_ms);
    }
}
