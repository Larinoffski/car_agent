<?php

namespace App\Modules\Listings\Jobs;

use App\Modules\Listings\Embedding\EmbeddingBatchResult;
use App\Modules\Listings\Embedding\ListingEmbeddingText;
use App\Modules\Listings\Models\Listing;
use App\Shared\Embedding\Embedder;
use App\Shared\VectorStore\VectorStore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

/**
 * Embeds a batch of listings. A listing whose stored hash matches the current text and model is left alone,
 * so running the job again costs a read and no embedder call (`$force` overrides that).
 *
 * Three steps, so that no lock or connection is held while a (possibly remote) embedder works: read the rows
 * and hash their texts without a lock; embed; then, in one short transaction, lock the rows with SKIP LOCKED
 * and write each vector only if the row's text still hashes to what was embedded. A row another worker holds,
 * a deleted row and a row edited meanwhile are counted as skipped and are picked up by the next run.
 */
final class EmbedListings implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const array COLUMNS = ['id', 'title', 'make', 'model', 'year', 'body_type', 'transmission', 'fuel_type', 'description', 'embedding_hash'];

    public int $tries = 3;

    /** Seconds; a worker kills the job after this, so it bounds how long a hung provider call can hold a worker. */
    public int $timeout = 120;

    /**
     * @param  list<int>  $ids
     */
    public function __construct(
        public readonly array $ids,
        public readonly bool $force = false,
    ) {}

    /** @return list<int> Seconds to wait before each retry. */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(Embedder $embedder, VectorStore $vectors, ListingEmbeddingText $texts): EmbeddingBatchResult
    {
        $ids = array_values(array_unique($this->ids));
        $model = $embedder->model();

        // 1. Read without a lock. Not select *: the vector column would travel for nothing.
        $pending = [];
        $unchanged = 0;

        foreach ($this->read($ids) as $listing) {
            $hash = $texts->hash($model, $texts->text($listing));

            if (! $this->force && $listing->embedding_hash === $hash) {
                $unchanged++;

                continue;
            }

            $pending[$listing->id] = ['text' => $texts->text($listing), 'hash' => $hash];
        }

        // 2. Embed, outside any transaction.
        $toWrite = [];
        $emptyIds = [];

        if ($pending !== []) {
            $keys = array_keys($pending);
            $embeddings = $embedder->embed(array_column($pending, 'text'));

            if (count($embeddings) !== count($keys)) {
                throw new UnexpectedValueException(sprintf('The embedder returned %d vectors for %d texts.', count($embeddings), count($keys)));
            }

            foreach ($embeddings as $i => $vector) {
                if (array_filter($vector, static fn (float $value): bool => $value !== 0.0) === []) {
                    $emptyIds[] = $keys[$i];

                    continue;
                }

                $toWrite[$keys[$i]] = ['vector' => $vector, 'hash' => $pending[$keys[$i]]['hash']];
            }
        }

        // 3. One short transaction: lock, check the text is still the one that was embedded, write.
        $embedded = $toWrite === [] ? 0 : DB::transaction(fn (): int => $this->write($toWrite, $model, $embedder, $vectors, $texts));

        $result = new EmbeddingBatchResult(
            $embedded,
            $unchanged,
            count($emptyIds),
            $emptyIds,
            count($ids) - $embedded - $unchanged - count($emptyIds),
        );

        if ($result->empty > 0) {
            Log::warning('Listings skipped: the text yields an all-zero vector.', ['ids' => $result->emptyIds]);
        }

        Log::info('Listings embedded.', ['embedded' => $result->embedded, 'unchanged' => $result->unchanged, 'empty' => $result->empty, 'skipped' => $result->skipped]);

        return $result;
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Listing>
     */
    private function read(array $ids, bool $lock = false): Collection
    {
        $query = Listing::query()->select(self::COLUMNS)->whereIn('id', $ids)->orderBy('id');

        return $lock ? $query->lock('FOR UPDATE SKIP LOCKED')->get() : $query->get();
    }

    /**
     * @param  array<int, array{vector: list<float>, hash: string}>  $toWrite
     */
    private function write(array $toWrite, string $model, Embedder $embedder, VectorStore $vectors, ListingEmbeddingText $texts): int
    {
        $written = 0;

        foreach ($this->read(array_keys($toWrite), lock: true) as $listing) {
            $item = $toWrite[$listing->id];

            // Edited since it was read: the vector describes the old text. Leave it for the next run.
            if ($texts->hash($model, $texts->text($listing)) !== $item['hash']) {
                continue;
            }

            $vectors->upsert('listings', (string) $listing->id, $item['vector']);
            Listing::query()->whereKey($listing->id)->update([
                'embedding_model' => $model,
                'embedding_hash' => $item['hash'],
                'embedded_at' => now(),
            ]);
            $written++;
        }

        return $written;
    }
}
