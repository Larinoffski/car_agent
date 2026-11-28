<?php

namespace App\Modules\Knowledge\Retrieval;

use App\Modules\Knowledge\Enums\DocumentTopic;

/**
 * Where a passage comes from, precisely enough to check it: the offsets are characters (code points) into the body
 * of the document, `startOffset` from 0 and `endOffset` exclusive, so the passage is
 * `mb_substr($body, $startOffset, $endOffset - $startOffset)`.
 *
 * The citation is valid for the body whose SHA-256 is `contentHash`: the body the chunk was cut from. A document
 * edited after it was indexed keeps returning its old chunks, with offsets that no longer fit the new body, until
 * `knowledge:index` runs again; a client compares `contentHash` with the hash of the body it holds, and treats a
 * difference as a stale citation.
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
        public string $contentHash,
    ) {}
}
