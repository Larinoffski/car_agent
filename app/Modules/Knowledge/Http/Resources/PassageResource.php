<?php

namespace App\Modules\Knowledge\Http\Resources;

use App\Modules\Knowledge\Retrieval\Passage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A passage with the citation that locates it in its document.
 *
 * @property Passage $resource
 */
class PassageResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $citation = $this->resource->citation;

        return [
            'text' => $this->resource->text,
            'score' => $this->resource->score,
            'citation' => [
                'document_id' => $citation->documentId,
                'document_title' => $citation->documentTitle,
                'dealer_id' => $citation->dealerId,
                'topic' => $citation->topic->value,
                'chunk_position' => $citation->chunkPosition,
                'start_offset' => $citation->startOffset,
                'end_offset' => $citation->endOffset,
                'content_hash' => $citation->contentHash,
            ],
        ];
    }
}
