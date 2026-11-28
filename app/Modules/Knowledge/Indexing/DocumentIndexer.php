<?php

namespace App\Modules\Knowledge\Indexing;

use App\Modules\Knowledge\Chunking\Chunker;
use App\Shared\Embedding\BatchEmbedding;
use App\Shared\Embedding\Embedder;
use App\Shared\Embedding\EmbeddingHash;
use App\Shared\VectorStore\VectorStore;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;

/**
 * Chunks dealer documents and embeds the chunks (ADR 0048). Idempotent at two levels, by hash:
 *
 * - A document is cut again only when the SHA-256 of its body or the chunker's "size:overlap" differs from what
 *   it recorded when its chunks were written. The chunks of a changed document are replaced in one transaction
 *   (delete, insert, record), so a reader sees the old chunks or the new ones, never a mix.
 * - A chunk is embedded only when no stored vector has the same text and model (a text that embeds to nothing is
 *   recorded by its hash with no vector, so it counts as embedded): the new chunk of a changed
 *   document takes the vector of an old chunk with the same text, and a changed model re-embeds every chunk
 *   without cutting the document again.
 *
 * As in EmbedListings (ADR 0043), nothing is locked while the embedder works: the rows are read without a lock,
 * the texts embedded, and only then does one short transaction lock the document with SKIP LOCKED, check that
 * its body still hashes to what was chunked and write. A document that is locked, deleted or edited meanwhile is
 * counted as skipped and picked up by the next run.
 */
final class DocumentIndexer
{
    public function __construct(
        private readonly Embedder $embedder,
        private readonly VectorStore $vectors,
        private readonly Chunker $chunker,
        private readonly ConnectionInterface $db,
    ) {}

    /**
     * @param  bool  $force  Cut and embed every document again, whatever its hashes say.
     */
    public function indexAll(bool $force = false): IndexResult
    {
        $result = new IndexResult;

        /** @var list<int> $ids */
        $ids = $this->db->table('dealer_documents')->orderBy('id')->pluck('id')->all();
        foreach ($ids as $id) {
            $result = $result->plus($this->index($id, $force));
        }

        Log::info('Dealer documents indexed.', [
            'documents_chunked' => $result->documentsChunked, 'documents_refreshed' => $result->documentsRefreshed,
            'documents_unchanged' => $result->documentsUnchanged, 'documents_skipped' => $result->documentsSkipped,
            'chunks_embedded' => $result->chunksEmbedded, 'chunks_reused' => $result->chunksReused,
            'chunks_unchanged' => $result->chunksUnchanged, 'chunks_empty' => $result->chunksEmpty,
        ]);

        return $result;
    }

    public function index(int $documentId, bool $force = false): IndexResult
    {
        // 1. Read without a lock.
        $document = $this->db->table('dealer_documents')->where('id', $documentId)->first(['id', 'body', 'content_hash', 'chunked_with']);
        if ($document === null) {
            return new IndexResult(documentsSkipped: 1);
        }

        /** @var object{id: int, body: string, content_hash: string|null, chunked_with: string|null} $document */
        $bodyHash = hash('sha256', $document->body);
        $model = $this->embedder->model();

        /** @var list<object{id: int, content: string, embedding_hash: string|null}> $existing */
        $existing = $this->db->table('document_chunks')->where('document_id', $documentId)->orderBy('position')->get(['id', 'content', 'embedding_hash'])->all();

        $upToDate = ! $force && $document->content_hash === $bodyHash && $document->chunked_with === $this->chunker->signature();

        return $upToDate
            ? $this->refresh($document->id, $bodyHash, $model, $existing)
            : $this->rechunk($document->id, $document->body, $bodyHash, $model, $existing, $force);
    }

    /**
     * The chunks are current; embed those whose stored embedding is not (a new model, or none yet).
     *
     * @param  list<object{id: int, content: string, embedding_hash: string|null}>  $existing
     */
    private function refresh(int $documentId, string $bodyHash, string $model, array $existing): IndexResult
    {
        $stale = [];
        foreach ($existing as $chunk) {
            if ($chunk->embedding_hash !== EmbeddingHash::of($model, $chunk->content)) {
                $stale[$chunk->id] = $chunk->content;
            }
        }

        if ($stale === []) {
            return new IndexResult(documentsUnchanged: 1, chunksUnchanged: count($existing));
        }

        $embedded = BatchEmbedding::embed($this->embedder, $stale);

        /** @var IndexResult $result */
        $result = $this->db->transaction(function () use ($documentId, $bodyHash, $model, $existing, $stale, $embedded): IndexResult {
            if ($this->lockedBodyHash($documentId) !== $bodyHash) {
                return new IndexResult(documentsSkipped: 1);
            }

            /** @var array<int, string> $stillThere */
            $stillThere = $this->db->table('document_chunks')->where('document_id', $documentId)->pluck('content', 'id')->all();
            $written = 0;
            foreach ($embedded['vectors'] as $id => $vector) {
                // Replaced by another run meanwhile: leave it for the next one.
                if (($stillThere[$id] ?? null) !== $stale[$id]) {
                    continue;
                }

                $this->store($id, $vector, $model, $stale[$id]);
                $written++;
            }

            $empty = 0;
            foreach ($embedded['empty'] as $id) {
                if (($stillThere[$id] ?? null) === $stale[$id]) {
                    $this->storeWithoutVector($id, $model, $stale[$id]);
                    $empty++;
                }
            }

            return new IndexResult(
                documentsRefreshed: 1,
                chunksEmbedded: $written,
                chunksUnchanged: count($existing) - count($stale),
                chunksEmpty: $empty,
            );
        });

        return $result;
    }

    /**
     * @param  list<object{id: int, content: string, embedding_hash: string|null}>  $existing
     */
    private function rechunk(int $documentId, string $body, string $bodyHash, string $model, array $existing, bool $force): IndexResult
    {
        $chunks = $this->chunker->chunk($body);
        $hashes = array_map(fn ($chunk): string => EmbeddingHash::of($model, $chunk->content), $chunks);

        // A new chunk with the text of an old one (same model) takes its vector instead of asking the embedder.
        $reusable = $force ? [] : $this->storedVectors($documentId, array_values(array_unique($hashes)));
        $toEmbed = [];
        foreach ($chunks as $i => $chunk) {
            if (! isset($reusable[$hashes[$i]])) {
                $toEmbed[$chunk->position] = $chunk->content;
            }
        }
        $embedded = BatchEmbedding::embed($this->embedder, $toEmbed);

        /** @var IndexResult $result */
        $result = $this->db->transaction(function () use ($documentId, $bodyHash, $model, $chunks, $hashes, $reusable, $embedded, $force): IndexResult {
            $locked = $this->lockDocument($documentId);
            if ($locked === null || hash('sha256', $locked->body) !== $bodyHash) {
                return new IndexResult(documentsSkipped: 1);
            }

            // Another run cut this body the same way after it was read here: its chunks are current.
            if (! $force && $locked->content_hash === $bodyHash && $locked->chunked_with === $this->chunker->signature()) {
                return new IndexResult(documentsUnchanged: 1, chunksUnchanged: $this->db->table('document_chunks')->where('document_id', $documentId)->count());
            }

            $this->db->table('document_chunks')->where('document_id', $documentId)->delete();

            $new = 0;
            $reused = 0;
            foreach ($chunks as $i => $chunk) {
                $id = (int) $this->db->table('document_chunks')->insertGetId([
                    'document_id' => $documentId, 'position' => $chunk->position, 'content' => $chunk->content,
                    'start_offset' => $chunk->start, 'end_offset' => $chunk->end,
                ]);

                if (isset($reusable[$hashes[$i]])) {
                    $this->store($id, $reusable[$hashes[$i]], $model, $chunk->content);
                    $reused++;
                } elseif (isset($embedded['vectors'][$chunk->position])) {
                    $this->store($id, $embedded['vectors'][$chunk->position], $model, $chunk->content);
                    $new++;
                } else {
                    $this->storeWithoutVector($id, $model, $chunk->content);
                }
            }

            $this->db->table('dealer_documents')->where('id', $documentId)->update([
                'content_hash' => $bodyHash,
                'chunked_with' => $this->chunker->signature(),
            ]);

            return new IndexResult(documentsChunked: 1, chunksEmbedded: $new, chunksReused: $reused, chunksEmpty: count($embedded['empty']));
        });

        return $result;
    }

    /**
     * Locks the document; null when the row is gone or another worker holds it.
     *
     * @return object{body: string, content_hash: string|null, chunked_with: string|null}|null
     */
    private function lockDocument(int $documentId): ?object
    {
        /** @var object{body: string, content_hash: string|null, chunked_with: string|null}|null $locked */
        $locked = $this->db->selectOne('SELECT body, content_hash, chunked_with FROM dealer_documents WHERE id = ? FOR UPDATE SKIP LOCKED', [$documentId]);

        return $locked;
    }

    /** The hash of the locked document's body, to compare with what was read; null as in lockDocument(). */
    private function lockedBodyHash(int $documentId): ?string
    {
        $locked = $this->lockDocument($documentId);

        return $locked === null ? null : hash('sha256', $locked->body);
    }

    /**
     * The stored vectors of the document's chunks whose embedding hash is one of $hashes.
     *
     * @param  list<string>  $hashes
     * @return array<string, list<float>> embedding hash => vector
     */
    private function storedVectors(int $documentId, array $hashes): array
    {
        if ($hashes === []) {
            return [];
        }

        $rows = $this->db->select(
            'SELECT embedding_hash, embedding::text AS vector FROM document_chunks WHERE document_id = ? AND embedding IS NOT NULL AND embedding_hash IN ('.implode(', ', array_fill(0, count($hashes), '?')).')',
            [$documentId, ...$hashes],
        );

        $vectors = [];
        foreach ($rows as $row) {
            /** @var object{embedding_hash: string, vector: string} $row */
            /** @var list<int|float|string> $decoded */
            $decoded = json_decode($row->vector, true, 4, JSON_THROW_ON_ERROR);
            $vectors[$row->embedding_hash] = array_map(floatval(...), $decoded);
        }

        return $vectors;
    }

    /**
     * Records that the text was embedded and has no vector (all zeros, which the store rejects), so the next run
     * finds it current instead of asking the embedder again.
     */
    private function storeWithoutVector(int $chunkId, string $model, string $content): void
    {
        $this->db->table('document_chunks')->where('id', $chunkId)->update([
            'embedding_model' => $model,
            'embedding_hash' => EmbeddingHash::of($model, $content),
            'embedded_at' => now(),
        ]);
    }

    /**
     * @param  list<float>  $vector
     */
    private function store(int $chunkId, array $vector, string $model, string $content): void
    {
        $this->vectors->upsert('document_chunks', (string) $chunkId, $vector);
        $this->db->table('document_chunks')->where('id', $chunkId)->update([
            'embedding_model' => $model,
            'embedding_hash' => EmbeddingHash::of($model, $content),
            'embedded_at' => now(),
        ]);
    }
}
