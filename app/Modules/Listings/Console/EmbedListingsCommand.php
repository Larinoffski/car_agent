<?php

namespace App\Modules\Listings\Console;

use App\Modules\Listings\Embedding\EmbeddingBatchResult;
use App\Modules\Listings\Jobs\EmbedListings;
use App\Modules\Listings\Models\Listing;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class EmbedListingsCommand extends Command
{
    private const int MAX_BATCH = 5000;

    protected $signature = 'listings:embed
        {--batch=200 : Listings per job}
        {--sync : Run the batches here instead of queueing them}
        {--all : Re-embed listings whose stored embedding is still current}';

    protected $description = 'Embed listings in batches; unchanged listings are skipped unless --all is given';

    public function handle(): int
    {
        $batch = filter_var($this->option('batch'), FILTER_VALIDATE_INT);

        if ($batch === false || $batch < 1 || $batch > self::MAX_BATCH) {
            $this->error('--batch must be an integer between 1 and '.self::MAX_BATCH.'.');

            return self::FAILURE;
        }

        $force = (bool) $this->option('all');
        $sync = (bool) $this->option('sync');
        $embedded = $unchanged = $empty = $skipped = $batches = 0;
        $started = microtime(true);

        Listing::query()->select('id')->chunkById($batch, function (Collection $listings) use ($force, $sync, &$embedded, &$unchanged, &$empty, &$skipped, &$batches): void {
            /** @var list<int> $ids */
            $ids = $listings->pluck('id')->all();
            $batches++;

            if (! $sync) {
                EmbedListings::dispatch($ids, $force);

                return;
            }

            /** @var EmbeddingBatchResult $result */
            $result = $this->laravel->call([new EmbedListings($ids, $force), 'handle']);
            $embedded += $result->embedded;
            $unchanged += $result->unchanged;
            $empty += $result->empty;
            $skipped += $result->skipped;
        });

        if ($sync) {
            $this->info(sprintf('Embedded %d, unchanged %d, empty %d, skipped %d. %d batches in %.1f s.', $embedded, $unchanged, $empty, $skipped, $batches, microtime(true) - $started));

            if ($skipped > 0) {
                $this->warn('Skipped listings were locked by another worker, deleted or edited during the run. Run the command again to embed them.');
            }
        } else {
            $this->info("Queued {$batches} batches; run a queue worker to process them. Counts are logged per batch.");
        }

        return self::SUCCESS;
    }
}
