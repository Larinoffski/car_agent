<?php

namespace App\Modules\Listings\Console;

use App\Modules\Listings\Enums\SearchMode;
use App\Modules\Listings\Models\Listing;
use App\Modules\Listings\Models\ListingTranslation;
use App\Modules\Listings\Retrieval\GoldenQuery;
use App\Modules\Listings\Retrieval\GoldenSet;
use App\Modules\Listings\Retrieval\RelevantListings;
use App\Modules\Listings\Retrieval\RetrievalMetrics;
use App\Modules\Listings\Search\ListingSearch;
use App\Modules\Listings\Search\ListingSearchHit;
use App\Shared\Translation\Language;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Runs every query of the golden set in each search mode and prints recall@10, MRR@10 and nDCG@10 per mode and
 * query class (docs/retrieval-eval.md). Metrics depend only on the database and the settings, so two runs on
 * the same database print the same numbers; latency does not, and --no-latency leaves it out.
 *
 * `--lang=fr` or `es` runs the golden set of that language on its translated index and, as the cross-language
 * baseline, the same queries on the English index; `--lang=all` prints English, French and Spanish with their
 * baselines. The relevance rules are about the English listings, so they are the same in every language.
 */
class RetrievalEvalCommand extends Command
{
    private const int K = 10;

    protected $signature = 'listings:retrieval-eval
        {--lang=en : Language of the queries: en, fr, es, or all (English, then French and Spanish, each also against the English index)}
        {--file= : Golden set file (default resources/retrieval/golden-queries.json, golden-queries-fr.json or golden-queries-es.json by language; not with --lang=all)}
        {--parser= : Full-text parser for this run: websearch or or}
        {--rrf-k= : RRF k for this run}
        {--candidates= : Candidates per list in hybrid mode for this run}
        {--modes=fulltext,vector,hybrid : Modes to run, comma separated}
        {--no-latency : Leave out the latency column, so the output is the same on every run}';

    protected $description = 'Measure recall@10, MRR@10 and nDCG@10 of full-text, vector and hybrid search on the golden set';

    public function handle(RelevantListings $relevantListings): int
    {
        try {
            $sections = $this->sections();
            $modes = $this->modes();
            $this->applySettings();
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $relevant = [];
        foreach ($sections as $section) {
            foreach ($section['set']->queries as $query) {
                $key = $section['file'].'#'.$query->id;
                if (isset($relevant[$key])) {
                    continue;
                }
                $ids = $relevantListings->ids($query);
                if ($ids === []) {
                    $this->error("Golden query [{$query->id}] has no relevant listing in this database; the rules assume the data of `make seed`.");

                    return self::FAILURE;
                }
                $relevant[$key] = $ids;
            }
        }

        // Resolved after the settings above, so this run's overrides apply.
        $search = app(ListingSearch::class);
        $withLatency = ! $this->option('no-latency');
        $english = count($sections) === 1 && $sections[0]['title'] === null;

        $this->printHeader($sections, $english);

        foreach ($sections as $section) {
            if ($section['title'] !== null) {
                $this->line('');
                $this->line('## '.$section['title']);
                $this->line('');
            }

            $this->printSizes($section['set']->queries, $section['file'], $relevant);
            $this->line('');
            $this->printTable($section['set']->queries, $section['file'], $section['search'], $modes, $relevant, $search, $withLatency);
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<array{title: ?string, file: string, set: GoldenSet, search: Language}>  $sections
     */
    private function printHeader(array $sections, bool $english): void
    {
        $queries = $english ? sprintf('%d queries, ', count($sections[0]['set']->queries)) : '';
        $this->line(sprintf(
            '# Retrieval evaluation: %s%d active listings (%d embedded), top %d, embedder %s',
            $queries, Listing::query()->where('status', 'active')->count(),
            Listing::query()->whereNotNull('embedding')->count(), self::K, config()->string('embedding.provider'),
        ));
        $this->line(sprintf(
            'Settings: full-text parser %s, RRF k %d, candidates %d, hnsw.ef_search %d, iterative scan %s',
            config()->string('search.fulltext.parser'), config()->integer('search.hybrid.rrf_k'), config()->integer('search.hybrid.candidates'),
            config()->integer('vector.pgvector.ef_search'), config()->string('vector.pgvector.iterative_scan'),
        ));

        if (! $english) {
            $active = Listing::query()->where('status', 'active')->count();
            foreach (array_unique(array_map(static fn (array $section): string => $section['search']->value, $sections)) as $code) {
                $language = Language::from($code);
                if ($language->isSource()) {
                    continue;
                }
                $translated = ListingTranslation::query()->where('language', $code)->whereHas('listing', fn ($query) => $query->where('status', 'active'));
                $this->line(sprintf(
                    '%s translations: %d rows (%d embedded). Active listings without a %s translation: %d of %d.',
                    $language->label(), ListingTranslation::query()->where('language', $code)->count(),
                    ListingTranslation::query()->where('language', $code)->whereNotNull('embedding')->count(),
                    $language->label(), $active - $translated->count(), $active,
                ));
            }
        }
        $this->line('');
    }

    /**
     * @param  list<GoldenQuery>  $queries
     * @param  array<string, list<int>>  $relevant
     */
    private function printSizes(array $queries, string $file, array $relevant): void
    {
        $this->line('Relevant listings per query (min / median / max):');
        foreach (GoldenSet::CLASSES as $class) {
            $sizes = array_map(static fn (GoldenQuery $q): int => count($relevant[$file.'#'.$q->id]), array_filter($queries, static fn (GoldenQuery $q): bool => $q->class === $class));
            if ($sizes === []) {
                continue;
            }
            sort($sizes);
            $this->line(sprintf('- %s: %d / %d / %d', $class, $sizes[0], $sizes[intdiv(count($sizes), 2)], $sizes[array_key_last($sizes)]));
        }
    }

    /**
     * @param  list<GoldenQuery>  $queries
     * @param  list<SearchMode>  $modes
     * @param  array<string, list<int>>  $relevant
     */
    private function printTable(array $queries, string $file, Language $language, array $modes, array $relevant, ListingSearch $search, bool $withLatency): void
    {
        $rows = [];
        foreach ($modes as $mode) {
            $results = [];
            foreach ($queries as $query) {
                if ($withLatency) {
                    // One untimed call per query warms the caches, so the timed call measures a warm system.
                    $search->search($mode, $query->query, self::K, $query->filters, $language);
                }
                $started = hrtime(true);
                $hits = $search->search($mode, $query->query, self::K, $query->filters, $language);
                $milliseconds = (float) (hrtime(true) - $started) / 1e6;

                $ranked = array_map(static fn (ListingSearchHit $hit): int => $hit->listing->id, $hits);
                $ids = $relevant[$file.'#'.$query->id];
                $results[$query->class][] = [
                    'recall' => RetrievalMetrics::recallAtK($ranked, $ids, self::K),
                    'rr' => RetrievalMetrics::reciprocalRankAtK($ranked, $ids, self::K),
                    'ndcg' => RetrievalMetrics::ndcgAtK($ranked, $ids, self::K),
                    'ms' => $milliseconds,
                    'empty' => $hits === [] ? 1 : 0,
                    'relevant' => count($ids),
                ];
            }

            foreach ([...GoldenSet::CLASSES, 'all'] as $class) {
                $group = $class === 'all' ? array_merge(...array_values($results)) : ($results[$class] ?? []);
                if ($group !== []) {
                    $rows[] = $this->row($mode, $class, $group, $withLatency);
                }
            }
        }

        $headers = ['mode', 'query class', 'queries', 'empty results', 'recall@10', 'MRR@10', 'nDCG@10'];
        if ($withLatency) {
            $headers[] = 'median ms';
        }
        $this->line('| '.implode(' | ', $headers).' |');
        $this->line('|'.str_repeat('---|', count($headers)));
        foreach ($rows as $row) {
            $this->line('| '.implode(' | ', $row).' |');
        }
    }

    /**
     * What to run: the golden set of each language on the index of its language and, for a language other than
     * English, on the English index too (the cross-language baseline).
     *
     * @return non-empty-list<array{title: ?string, file: string, set: GoldenSet, search: Language}>
     */
    private function sections(): array
    {
        $option = $this->stringOption('lang') ?? 'en';
        $file = $this->stringOption('file');

        if ($option === 'all' && $file !== null) {
            throw new InvalidArgumentException('--file names one golden set, so it cannot be combined with --lang=all.');
        }

        $languages = $option === 'all' ? Language::cases() : [Language::tryFrom($option) ?? throw new InvalidArgumentException("Unknown language [{$option}]; use en, fr, es or all.")];
        $titled = $option !== 'en';
        $sections = [];

        foreach ($languages as $language) {
            $path = $file ?? resource_path('retrieval/'.($language->isSource() ? 'golden-queries.json' : "golden-queries-{$language->value}.json"));
            $set = GoldenSet::load($path);
            $sections[] = ['title' => $titled ? "{$language->label()} queries, {$language->label()} index" : null, 'file' => $path, 'set' => $set, 'search' => $language];

            if (! $language->isSource()) {
                $sections[] = ['title' => "{$language->label()} queries, English index (cross-language baseline)", 'file' => $path, 'set' => $set, 'search' => Language::En];
            }
        }

        return $sections;
    }

    /**
     * @param  non-empty-list<array{recall: float, rr: float, ndcg: float, ms: float, relevant: int, empty: int}>  $group
     * @return list<string>
     */
    private function row(SearchMode $mode, string $class, array $group, bool $withLatency): array
    {
        $mean = static fn (string $key): float => (float) array_sum(array_column($group, $key)) / (float) count($group);
        $row = [$mode->value, $class, (string) count($group), (string) array_sum(array_column($group, 'empty')), sprintf('%.3f', $mean('recall')), sprintf('%.3f', $mean('rr')), sprintf('%.3f', $mean('ndcg'))];

        if ($withLatency) {
            $times = array_column($group, 'ms');
            sort($times);
            $n = count($times);
            $row[] = sprintf('%.2f', $n % 2 === 1 ? $times[intdiv($n, 2)] : ($times[intdiv($n, 2) - 1] + $times[intdiv($n, 2)]) / 2.0);
        }

        return $row;
    }

    /** @return non-empty-list<SearchMode> */
    private function modes(): array
    {
        $modes = [];
        foreach (explode(',', $this->stringOption('modes') ?? '') as $name) {
            $modes[] = SearchMode::tryFrom(trim($name)) ?? throw new InvalidArgumentException("Unknown mode [{$name}]; use fulltext, vector or hybrid.");
        }

        return $modes;
    }

    private function applySettings(): void
    {
        if (($parser = $this->stringOption('parser')) !== null) {
            config(['search.fulltext.parser' => $parser]);
        }
        foreach (['rrf-k' => 'search.hybrid.rrf_k', 'candidates' => 'search.hybrid.candidates'] as $option => $key) {
            $value = $this->stringOption($option);
            if ($value !== null) {
                $int = filter_var($value, FILTER_VALIDATE_INT);
                if ($int === false || $int < 1) {
                    throw new InvalidArgumentException("--{$option} must be an integer of at least 1.");
                }
                config([$key => $int]);
            }
        }
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
