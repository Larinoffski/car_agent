<?php

namespace App\Modules\Knowledge\Console;

use App\Modules\Knowledge\Enums\RetrievalMode;
use App\Modules\Knowledge\Indexing\DocumentIndexer;
use App\Modules\Knowledge\Retrieval\GoldenQuestion;
use App\Modules\Knowledge\Retrieval\GoldenSet;
use App\Modules\Knowledge\Retrieval\QuestionResult;
use App\Modules\Knowledge\Retrieval\RelevantPassages;
use App\Modules\Knowledge\Retrieval\RetrievalEvaluation;
use App\Shared\Search\FullTextParser;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use RuntimeException;

/**
 * Runs every question of the golden set in each retrieval mode and prints recall@5, MRR@5, nDCG@5 and the
 * document-level hit rate per mode and question class (docs/rag.md). With --chunk-size and --overlap it first
 * cuts and embeds all documents again with those values, with --sweep it does so for every size:overlap pair and
 * compares them; the configured chunking is put back at the end of a sweep. Metrics depend only on the database
 * and the settings, so two runs on the same index print the same numbers; an HNSW index rebuilt in between can
 * change them slightly in the vector and hybrid modes (--exact removes that noise).
 */
class RetrievalEvalCommand extends Command
{
    private const int K = 5;

    protected $signature = 'knowledge:retrieval-eval
        {--file= : Golden set file (default resources/retrieval/knowledge-golden-queries.json)}
        {--modes=fulltext,vector,hybrid : Modes to run, comma separated}
        {--chunk-size= : Cut and embed all documents again with this chunk size first}
        {--overlap= : Cut and embed all documents again with this overlap first}
        {--sweep= : Compare size:overlap pairs, comma separated (e.g. 400:0,400:100): each is a fresh index}
        {--parser= : Full-text parser for this run: websearch or or}
        {--rrf-k= : RRF k for this run}
        {--candidates= : Candidates per list in hybrid mode for this run}
        {--exact : Search the vectors exactly (no HNSW index scan), which removes the index-build noise}
        {--rebuild-index : Rebuild the HNSW index before evaluating}';

    protected $description = 'Measure recall@5, MRR@5, nDCG@5 and the document hit rate of full-text, vector and hybrid retrieval on the golden set';

    public function handle(ConnectionInterface $db): int
    {
        try {
            $set = GoldenSet::load($this->stringOption('file') ?? resource_path('retrieval/knowledge-golden-queries.json'));
            $modes = $this->modes();
            $this->applySettings();
            $sweep = $this->sweep();
            $override = $this->chunkingOverride();
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $sizeSet = config()->integer('knowledge.chunking.size');
        $overlapSet = config()->integer('knowledge.chunking.overlap');
        $reindexes = $sweep !== [] || $override !== null;

        if ((int) $db->table('dealer_documents')->count() === 0 || (! $reindexes && (int) $db->table('document_chunks')->count() === 0)) {
            $this->error('There are no indexed chunks: run `make seed-docs` and `make index-docs` first.');

            return self::FAILURE;
        }

        try {
            if ($sweep !== []) {
                $this->runSweep($set, $modes, $sweep, $db, $sizeSet, $overlapSet);
            } else {
                if ($override !== null) {
                    $this->reindex($override[0], $override[1], $db);
                } elseif ($this->option('rebuild-index')) {
                    $this->rebuildIndex($db);
                }
                $this->runOnce($set, $modes, $db);
                if ($override !== null) {
                    $this->line('');
                    $this->line("The index is now cut with {$override[0]}:{$override[1]}; `make index-docs` puts the configured {$sizeSet}:{$overlapSet} back.");
                }
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<RetrievalMode>  $modes
     */
    private function runOnce(GoldenSet $set, array $modes, ConnectionInterface $db): void
    {
        $results = $this->evaluate($set, $modes, $db);
        $stats = $this->indexStats($db);

        $this->line(sprintf(
            '# Knowledge retrieval evaluation: %d questions, %d documents, %d chunks (average %.0f characters), top %d, embedder %s',
            count($set->questions), $stats['documents'], $stats['chunks'], $stats['average'], self::K, config()->string('embedding.provider'),
        ));
        $this->line(sprintf(
            'Settings: chunking %s, full-text parser %s, RRF k %d, candidates %d, hnsw.ef_search %d, iterative scan %s, vectors searched with %s',
            $stats['chunking'], config()->string('knowledge.retrieval.parser'), config()->integer('knowledge.retrieval.rrf_k'), config()->integer('knowledge.retrieval.candidates'),
            config()->integer('vector.pgvector.ef_search'), config()->string('vector.pgvector.iterative_scan'),
            $this->option('exact') ? 'exact search (no index scan)' : 'the HNSW index scan',
        ));
        $this->line('');

        $this->line('Relevant chunks per question (min / median / max):');
        $relevant = app(RelevantPassages::class);
        foreach (GoldenSet::CLASSES as $class) {
            $sizes = array_map(
                static fn (GoldenQuestion $q): int => count($relevant->for($q->rule)->groupIds()),
                array_filter($set->questions, static fn (GoldenQuestion $q): bool => $q->class === $class),
            );
            if ($sizes !== []) {
                sort($sizes);
                $this->line(sprintf('- %s: %d / %d / %d', $class, $sizes[0], $sizes[intdiv(count($sizes), 2)], $sizes[array_key_last($sizes)]));
            }
        }
        $this->line('');

        $headers = ['mode', 'question class', 'questions', 'empty results', 'unanswerable', 'recall@5', 'MRR@5', 'nDCG@5', 'document hit@5'];
        $this->line('| '.implode(' | ', $headers).' |');
        $this->line('|'.str_repeat('---|', count($headers)));
        foreach ($results as $mode => $perQuestion) {
            foreach ([...GoldenSet::CLASSES, 'all'] as $class) {
                $group = $class === 'all' ? $perQuestion : array_filter($perQuestion, static fn (QuestionResult $r): bool => $r->class === $class);
                if ($group !== []) {
                    $this->line('| '.implode(' | ', [$mode, $class, ...$this->summary($group)]).' |');
                }
            }
        }
    }

    /**
     * @param  list<RetrievalMode>  $modes
     * @param  non-empty-list<array{int, int}>  $pairs
     */
    private function runSweep(GoldenSet $set, array $modes, array $pairs, ConnectionInterface $db, int $sizeSet, int $overlapSet): void
    {
        $overall = [];
        $perClass = [];
        foreach ($pairs as [$size, $overlap]) {
            $index = $this->reindex($size, $overlap, $db, quiet: true);
            $stats = $this->indexStats($db);

            foreach ($this->evaluate($set, $modes, $db) as $mode => $results) {
                $overall[] = [(string) $size, (string) $overlap, (string) $stats['chunks'], sprintf('%.0f', $stats['average']), sprintf('%.1f', $index), $mode, ...$this->summary($results, withCount: false)];
                $classes = [];
                foreach (GoldenSet::CLASSES as $class) {
                    $group = array_filter($results, static fn (QuestionResult $r): bool => $r->class === $class);
                    $classes[] = $group === [] ? '-' : sprintf('%.3f', (float) array_sum(array_map(static fn (QuestionResult $r): float => $r->recall, $group)) / (float) count($group));
                }
                $perClass[] = [(string) $size, (string) $overlap, $mode, ...$classes];
            }
        }

        // The configured chunking goes back, whatever the sweep left in the index.
        config(['knowledge.chunking.size' => $sizeSet, 'knowledge.chunking.overlap' => $overlapSet]);
        app(DocumentIndexer::class)->indexAll();
        $this->rebuildIndex($db);

        $this->line(sprintf('# Chunking sweep: %d questions, top %d, embedder %s, full-text parser %s, RRF k %d, vectors searched with %s', count($set->questions), self::K, config()->string('embedding.provider'), config()->string('knowledge.retrieval.parser'), config()->integer('knowledge.retrieval.rrf_k'), $this->option('exact') ? 'exact search (no index scan)' : 'the HNSW index scan'));
        $this->line('');
        $this->markdownTable(['chunk size', 'overlap', 'chunks', 'avg chars', 'index s', 'mode', 'unanswerable', 'recall@5', 'MRR@5', 'nDCG@5', 'document hit@5'], $overall);
        $this->line('');
        $this->line('recall@5 per question class:');
        $this->markdownTable(['chunk size', 'overlap', 'mode', ...GoldenSet::CLASSES], $perClass);
        $this->line("The index is cut with the configured {$sizeSet}:{$overlapSet} again.");
    }

    /**
     * @param  list<RetrievalMode>  $modes
     * @return array<string, list<QuestionResult>> Mode name (or `chance`) => results, in question order.
     */
    private function evaluate(GoldenSet $set, array $modes, ConnectionInterface $db): array
    {
        // Resolved after the settings above, so this run's overrides apply.
        $evaluation = app(RetrievalEvaluation::class);

        $run = function () use ($set, $modes, $evaluation): array {
            // What a random ranking would score, to read the modes against.
            $results = ['chance' => array_map(fn (GoldenQuestion $q): QuestionResult => $evaluation->chance($q, self::K), $set->questions)];
            foreach ($modes as $mode) {
                $results[$mode->value] = $evaluation->evaluate($set, $mode, self::K);
            }

            return $results;
        };

        if (! $this->option('exact')) {
            return $run();
        }

        // Transaction-local: no index scan, so the vectors are compared one by one, whatever the HNSW build looks like.
        /** @var array<string, list<QuestionResult>> */
        return $db->transaction(function () use ($db, $run): array {
            $db->statement('SET LOCAL enable_indexscan = off');

            return $run();
        });
    }

    /**
     * Cuts and embeds every document again with the given values, then rebuilds the index so each configuration
     * is measured on a fresh build.
     *
     * @return float Seconds the indexing took (chunking, embedding and storing; not the index rebuild).
     */
    private function reindex(int $size, int $overlap, ConnectionInterface $db, bool $quiet = false): float
    {
        config(['knowledge.chunking.size' => $size, 'knowledge.chunking.overlap' => $overlap]);

        $started = microtime(true);
        app(DocumentIndexer::class)->indexAll(force: true);
        $seconds = microtime(true) - $started;
        $this->rebuildIndex($db);

        if (! $quiet) {
            $this->line(sprintf('Cut and embedded the documents with %d:%d in %.1f s.', $size, $overlap, $seconds));
            $this->line('');
        }

        return $seconds;
    }

    private function rebuildIndex(ConnectionInterface $db): void
    {
        $db->statement('REINDEX INDEX document_chunks_embedding_hnsw');
    }

    /** @return array{documents: int, chunks: int, average: float, chunking: string} */
    private function indexStats(ConnectionInterface $db): array
    {
        /** @var object{chunks: int, average: float|string|null} $chunks */
        $chunks = $db->selectOne('SELECT count(*) AS chunks, avg(char_length(content)) AS average FROM document_chunks');
        /** @var list<string> $chunking */
        $chunking = $db->table('dealer_documents')->whereNotNull('chunked_with')->distinct()->orderBy('chunked_with')->pluck('chunked_with')->all();

        return [
            'documents' => (int) $db->table('dealer_documents')->count(),
            'chunks' => (int) $chunks->chunks,
            'average' => (float) ($chunks->average ?? 0),
            'chunking' => $chunking === [] ? 'none' : implode(', ', $chunking),
        ];
    }

    /**
     * @param  array<array-key, QuestionResult>  $group
     * @return list<string>
     */
    private function summary(array $group, bool $withCount = true): array
    {
        $count = count($group);
        $mean = static fn (callable $value): float => (float) array_sum(array_map($value, $group)) / (float) $count;
        $unanswerable = count(array_filter($group, static fn (QuestionResult $r): bool => $r->unanswerable));

        return [
            ...($withCount ? [(string) $count, (string) count(array_filter($group, static fn (QuestionResult $r): bool => $r->empty))] : []),
            (string) $unanswerable,
            sprintf('%.3f', $mean(static fn (QuestionResult $r): float => $r->recall)),
            sprintf('%.3f', $mean(static fn (QuestionResult $r): float => $r->reciprocalRank)),
            sprintf('%.3f', $mean(static fn (QuestionResult $r): float => $r->ndcg)),
            sprintf('%.3f', $mean(static fn (QuestionResult $r): float => $r->documentHit)),
        ];
    }

    /** @return non-empty-list<RetrievalMode> */
    private function modes(): array
    {
        $modes = [];
        foreach (explode(',', $this->stringOption('modes') ?? '') as $name) {
            $modes[] = RetrievalMode::tryFrom(trim($name)) ?? throw new InvalidArgumentException("Unknown mode [{$name}]; use fulltext, vector or hybrid.");
        }

        return $modes;
    }

    /** @return list<array{int, int}> */
    private function sweep(): array
    {
        $value = $this->stringOption('sweep');
        if ($value === null) {
            return [];
        }

        $pairs = [];
        foreach (explode(',', $value) as $pair) {
            if (preg_match('/^(\d+):(\d+)$/', trim($pair), $m) !== 1 || (int) $m[1] < 1 || (int) $m[2] >= (int) $m[1]) {
                throw new InvalidArgumentException("--sweep takes size:overlap pairs with a size of at least 1 and an overlap smaller than it, got [{$pair}].");
            }
            $pairs[] = [(int) $m[1], (int) $m[2]];
        }

        return $pairs;
    }

    /** @return array{int, int}|null */
    private function chunkingOverride(): ?array
    {
        $size = $this->stringOption('chunk-size');
        $overlap = $this->stringOption('overlap');
        if ($size === null && $overlap === null) {
            return null;
        }

        $size = $size === null ? config()->integer('knowledge.chunking.size') : filter_var($size, FILTER_VALIDATE_INT);
        $overlap = $overlap === null ? config()->integer('knowledge.chunking.overlap') : filter_var($overlap, FILTER_VALIDATE_INT);
        if ($size === false || $overlap === false || $size < 1 || $overlap < 0 || $overlap >= $size) {
            throw new InvalidArgumentException('--chunk-size must be at least 1 and --overlap at least 0 and smaller than the size.');
        }

        return [$size, $overlap];
    }

    private function applySettings(): void
    {
        if (($parser = $this->stringOption('parser')) !== null) {
            if (FullTextParser::tryFrom($parser) === null) {
                throw new InvalidArgumentException('--parser must be one of: '.implode(', ', array_column(FullTextParser::cases(), 'value')).'.');
            }
            config(['knowledge.retrieval.parser' => $parser]);
        }
        foreach (['rrf-k' => 'knowledge.retrieval.rrf_k', 'candidates' => 'knowledge.retrieval.candidates'] as $option => $key) {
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

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     */
    private function markdownTable(array $headers, array $rows): void
    {
        $this->line('| '.implode(' | ', $headers).' |');
        $this->line('|'.str_repeat('---|', count($headers)));
        foreach ($rows as $row) {
            $this->line('| '.implode(' | ', $row).' |');
        }
    }
}
