<?php

namespace App\Modules\Knowledge\Chunking;

/**
 * A passage of a document body. `start` and `end` are character offsets (code points, not bytes) into the body,
 * `start` counted from 0 and `end` exclusive, so `mb_substr($body, $start, $end - $start) === $content`; in
 * PostgreSQL the same passage is `substr(body, start + 1, end - start)`.
 */
final readonly class Chunk
{
    public function __construct(
        public int $position,
        public string $content,
        public int $start,
        public int $end,
    ) {}
}
