<?php

namespace App\Modules\Listings\Jobs;

use App\Modules\Listings\Embedding\EmbeddingBatchResult;
use App\Modules\Listings\Embedding\ListingEmbeddingText;
use App\Modules\Listings\Models\Listing;
use App\Shared\Embedding\Embedder;
use App\Shared\VectorStore\VectorStore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Embeds a batch of listings. A listing whose stored hash matches the current text and model is left alone,
 * so running the job again costs a read and no embedder call (`$force` overrides that).
 *
 * The whole batch runs in one transaction that locks its rows with SKIP LOCKED: a worker that gets an
 * overlapping batch skips what another worker is embedding instead of embedding it twice, and a failure
 * rolls everything back, so a retry starts clean.
 */
final class EmbedListings implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /**
     * @param  list<int>  $ids
     */
    public function __construct(
        public readonly array $ids,
        public readonly bool $force = false,
    ) {}

    public function handle(Embedder $embedder, VectorStore $vectors, ListingEmbeddingText $texts): EmbeddingBatchResult
    {
        $result = DB::transaction(function () use ($embedder, $vectors, $texts): EmbeddingBatchResult {
            // Not select *: the vector column of every listing would travel for nothing.
            $listings = Listing::query()
                ->select(['id', 'title', 'make', 'model', 'year', 'body_type', 'transmission', 'fuel_type', 'description', 'embedding_hash'])
                ->whereIn('id', $this->ids)
                ->orderBy('id')
                ->lock('FOR UPDATE SKIP LOCKED')
                ->get();

            $model = $embedder->model();
            $pending = [];
            $unchanged = 0;

            foreach ($listings as $listing) {
                $text = $texts->text($listing);
                $hash = $texts->hash($model, $text);

                if (! $this->force && $listing->embedding_hash === $hash) {
                    $unchanged++;

                    continue;
                }

                $pending[] = ['id' => $listing->id, 'text' => $text, 'hash' => $hash];
            }

            if ($pending === []) {
                return new EmbeddingBatchResult(unchanged: $unchanged);
            }

            $embedded = 0;
            $emptyIds = [];

            foreach ($embedder->embed(array_column($pending, 'text')) as $i => $vector) {
                ['id' => $id, 'hash' => $hash] = $pending[$i];

                if (array_filter($vector, static fn (float $value): bool => $value !== 0.0) === []) {
                    $emptyIds[] = $id;

                    continue;
                }

                $vectors->upsert('listings', (string) $id, $vector);
                Listing::query()->whereKey($id)->update([
                    'embedding_model' => $model,
                    'embedding_hash' => $hash,
                    'embedded_at' => now(),
                ]);
                $embedded++;
            }

            return new EmbeddingBatchResult($embedded, $unchanged, count($emptyIds), $emptyIds);
        });

        if ($result->empty > 0) {
            Log::warning('Listings skipped: the text yields an all-zero vector.', ['ids' => $result->emptyIds]);
        }

        return $result;
    }
}
