<?php

namespace App\Modules\Agent\Conversation;

use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Knowledge\Retrieval\Citation;

/**
 * A Citation as the array that is stored with a tool call or a turn and sent in the chat response, and back. The keys
 * are the ones of the `Citation` schema of the API contract, so the same array is the stored form and the wire form.
 */
final class CitationCodec
{
    /**
     * @return array{document_id: int, document_title: string, dealer_id: int, topic: string, chunk_position: int, start_offset: int, end_offset: int, content_hash: string}
     */
    public static function toArray(Citation $citation): array
    {
        return [
            'document_id' => $citation->documentId,
            'document_title' => $citation->documentTitle,
            'dealer_id' => $citation->dealerId,
            'topic' => $citation->topic->value,
            'chunk_position' => $citation->chunkPosition,
            'start_offset' => $citation->startOffset,
            'end_offset' => $citation->endOffset,
            'content_hash' => $citation->contentHash,
        ];
    }

    /**
     * @param  array{document_id: int, document_title: string, dealer_id: int, topic: string, chunk_position: int, start_offset: int, end_offset: int, content_hash: string}  $data
     */
    public static function fromArray(array $data): Citation
    {
        return new Citation(
            $data['document_id'], $data['document_title'], $data['dealer_id'], DocumentTopic::from($data['topic']),
            $data['chunk_position'], $data['start_offset'], $data['end_offset'], $data['content_hash'],
        );
    }
}
