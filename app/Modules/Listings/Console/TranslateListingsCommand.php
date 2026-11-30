<?php

namespace App\Modules\Listings\Console;

use App\Modules\Listings\Jobs\TranslateListings;
use App\Modules\Listings\Models\Listing;
use App\Modules\Listings\Translation\TranslationBatchResult;
use App\Shared\Translation\Language;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class TranslateListingsCommand extends Command
{
    private const int MAX_BATCH = 5000;

    protected $signature = 'listings:translate
        {--language=fr : Target language: fr or es}
        {--batch=200 : Listings per job}
        {--sync : Run the batches here instead of queueing them}
        {--all : Translate again listings whose stored translation is still current}';

    protected $description = 'Translate listings into a language and embed the translations; current translations are skipped unless --all is given';

    public function handle(): int
    {
        $language = Language::tryFrom(is_string($this->option('language')) ? $this->option('language') : '');
        if ($language === null || $language->isSource()) {
            $this->error('--language must be one of: '.implode(', ', array_map(static fn (Language $l): string => $l->value, Language::targets())).'.');

            return self::FAILURE;
        }

        $batch = filter_var($this->option('batch'), FILTER_VALIDATE_INT);
        if ($batch === false || $batch < 1 || $batch > self::MAX_BATCH) {
            $this->error('--batch must be an integer between 1 and '.self::MAX_BATCH.'.');

            return self::FAILURE;
        }

        $force = (bool) $this->option('all');
        $sync = (bool) $this->option('sync');
        $totals = ['translated' => 0, 'reembedded' => 0, 'unchanged' => 0, 'empty' => 0, 'skipped' => 0];
        $batches = 0;
        $started = microtime(true);

        Listing::query()->select('id')->chunkById($batch, function (Collection $listings) use ($language, $force, $sync, &$totals, &$batches): void {
            /** @var list<int> $ids */
            $ids = $listings->pluck('id')->all();
            $batches++;

            if (! $sync) {
                TranslateListings::dispatch($ids, $language, $force);

                return;
            }

            /** @var TranslationBatchResult $result */
            $result = $this->laravel->call([new TranslateListings($ids, $language, $force), 'handle']);
            foreach (array_keys($totals) as $count) {
                $totals[$count] += $result->{$count};
            }
        });

        if ($sync) {
            $this->info(sprintf(
                'Translated %d, re-embedded %d, unchanged %d, empty %d, skipped %d. %d batches in %.1f s.',
                $totals['translated'], $totals['reembedded'], $totals['unchanged'], $totals['empty'], $totals['skipped'], $batches, microtime(true) - $started,
            ));

            if ($totals['skipped'] > 0) {
                $this->warn('Skipped listings were locked by another worker, deleted or edited during the run. Run the command again to translate them.');
            }
        } else {
            $this->info("Queued {$batches} batches; run a queue worker to process them. Counts are logged per batch.");
        }

        // A listing without a translation is not found by a search in that language (docs/multilingual.md).
        $untranslated = Listing::query()->whereDoesntHave('translations', fn ($query) => $query->where('language', $language->value))->count();
        $this->line(sprintf('Without a %s translation: %d of %d listings.', $language->label(), $untranslated, Listing::query()->count()));

        return self::SUCCESS;
    }
}
