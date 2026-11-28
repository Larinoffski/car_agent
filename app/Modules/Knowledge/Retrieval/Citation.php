<?php

namespace App\Modules\Knowledge\Retrieval;

use App\Modules\Knowledge\Enums\DocumentTopic;

/**
 * Where a passage comes from, precisely enough to check it: the offsets are characters (code points) into the body
 * of the document, `startOffset` from 0 and `endOffset` exclusive, so the passage is
 * `mb_substr($body, $startOffset, $endOffset - $startOffset)`.
 */
final readonly class Citation
{
    public function __construct(
        public int $documentId,
        public string $documentTitle,
        public int $dealerId,
        public DocumentTopic $topic,
        public int $chunkPosition,
        public int $startOffset,
        public int $endOffset,
    ) {}
}
