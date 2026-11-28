<?php

namespace App\Modules\Knowledge\Indexing;

final readonly class IndexResult
{
    /**
     * @param  int  $documentsChunked  Chunks replaced: the body or the chunking parameters changed, or the document was never indexed.
     * @param  int  $documentsRefreshed  Chunks kept, but some were embedded again (a new model, or an embedding missing).
     * @param  int  $documentsUnchanged  Nothing to do: the chunks and their embeddings are current.
     * @param  int  $documentsSkipped  Not processed: deleted, locked by another worker, or edited while being embedded. A new run picks them up.
     * @param  int  $chunksEmbedded  Vectors written after an embedder call.
     * @param  int  $chunksReused  Vectors of an old chunk with the same text and model, carried over to the new chunk: no embedder call.
     * @param  int  $chunksUnchanged  Left alone: the stored embedding is current.
     * @param  int  $chunksEmpty  Recorded as embedded but stored without a vector: the text yields an all-zero vector, which the store rejects. Counted when recorded, not on later runs.
     */
    public function __construct(
        public int $documentsChunked = 0,
        public int $documentsRefreshed = 0,
        public int $documentsUnchanged = 0,
        public int $documentsSkipped = 0,
        public int $chunksEmbedded = 0,
        public int $chunksReused = 0,
        public int $chunksUnchanged = 0,
        public int $chunksEmpty = 0,
    ) {}

    public function plus(self $other): self
    {
        return new self(
            $this->documentsChunked + $other->documentsChunked,
            $this->documentsRefreshed + $other->documentsRefreshed,
            $this->documentsUnchanged + $other->documentsUnchanged,
            $this->documentsSkipped + $other->documentsSkipped,
            $this->chunksEmbedded + $other->chunksEmbedded,
            $this->chunksReused + $other->chunksReused,
            $this->chunksUnchanged + $other->chunksUnchanged,
            $this->chunksEmpty + $other->chunksEmpty,
        );
    }
}
