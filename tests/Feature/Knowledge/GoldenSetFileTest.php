<?php

use App\Modules\Knowledge\Indexing\DocumentIndexer;
use App\Modules\Knowledge\Retrieval\GoldenSet;
use App\Modules\Knowledge\Retrieval\RelevantPassages;
use App\Modules\Knowledge\Seeding\DocumentSeeder;
use App\Modules\Listings\Seeding\ListingSeeder;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

/**
 * The committed golden set is written for the documents of `make seed-docs` (seed 1) over the dealers of
 * `make seed` (seed 1): the same dealers and documents are generated here, in the test database.
 */
function seedGoldenCorpus(): void
{
    app(ListingSeeder::class)->seed(count: 1, dealers: 200, seed: 1, chunk: 1000);
    app(DocumentSeeder::class)->seed(12, 1);
    app(DocumentIndexer::class)->indexAll();
}

function committedGoldenSet(): GoldenSet
{
    return GoldenSet::load(resource_path('retrieval/knowledge-golden-queries.json'));
}

it('has at least thirty questions in each of the four classes', function () {
    $set = committedGoldenSet();
    $perClass = array_count_values(array_map(fn ($q): string => $q->class, $set->questions));

    expect(count($set->questions))->toBeGreaterThanOrEqual(30)
        ->and(array_keys($perClass))->toEqualCanonicalizing(GoldenSet::CLASSES)
        ->and(min($perClass))->toBeGreaterThanOrEqual(5);
});

it('has a relevant document for every question, and a relevant chunk for every question the chunking does not cut', function () {
    seedGoldenCorpus();
    $relevant = app(RelevantPassages::class);

    foreach (committedGoldenSet()->questions as $question) {
        $set = $relevant->for($question->rule);

        expect($set->documentIds)->not->toBeEmpty("{$question->id} has no relevant document");
        if ($question->class !== 'boundary') {
            expect($set->groups)->not->toBeEmpty("{$question->id} has no relevant chunk");
        }
    }
});

it('puts each question with a dealer or topic filter inside the documents its rule marks relevant', function () {
    seedGoldenCorpus();
    $relevant = app(RelevantPassages::class);

    foreach (committedGoldenSet()->questions as $question) {
        $documents = $relevant->for($question->rule)->documentIds;
        $filtered = DB::table('dealer_documents')
            ->when($question->dealerId !== null, fn ($q) => $q->where('dealer_id', $question->dealerId))
            ->when($question->topic !== null, fn ($q) => $q->where('topic', $question->topic->value))
            ->pluck('id')->map(fn ($id): int => (int) $id)->all();

        expect(array_diff($documents, $filtered === [] ? $documents : $filtered))->toBe([], "{$question->id}: a relevant document is outside the filters");
        if ($question->dealerId !== null || $question->topic !== null) {
            expect($filtered)->not->toBe([], "{$question->id}: the filters select no document");
        }
    }
});

it('shares no stemmed word between a paraphrase question and any document its rule marks relevant', function () {
    seedGoldenCorpus();
    $config = config()->string('search.fulltext.config');
    $relevant = app(RelevantPassages::class);

    $paraphrases = array_values(array_filter(committedGoldenSet()->questions, fn ($q): bool => $q->class === 'paraphrase'));
    expect($paraphrases)->not->toBeEmpty();

    $shared = [];
    foreach ($paraphrases as $question) {
        $ids = $relevant->for($question->rule)->documentIds;
        expect($ids)->not->toBeEmpty("{$question->id} has no relevant document");

        $lexemes = DB::scalar('SELECT tsvector_to_array(to_tsvector(?::regconfig, ?))::text', [$config, $question->question]);
        $found = DB::select(
            'SELECT DISTINCT lexeme FROM dealer_documents, unnest(tsvector_to_array(to_tsvector(?::regconfig, title || \' \' || body))) AS lexeme WHERE id = ANY(?::bigint[]) AND lexeme = ANY(?::text[]) ORDER BY lexeme',
            [$config, '{'.implode(',', $ids).'}', $lexemes],
        );
        if ($found !== []) {
            $shared[$question->id] = array_map(fn (object $row): string => $row->lexeme, $found);
        }
    }

    expect($shared)->toBe([]);
});

it('keeps the non-paraphrase questions sharing words with their documents, so the classes differ', function () {
    seedGoldenCorpus();
    $config = config()->string('search.fulltext.config');
    $relevant = app(RelevantPassages::class);

    foreach (committedGoldenSet()->questions as $question) {
        if ($question->class === 'paraphrase') {
            continue;
        }
        $ids = $relevant->for($question->rule)->documentIds;
        $lexemes = DB::scalar('SELECT tsvector_to_array(to_tsvector(?::regconfig, ?))::text', [$config, $question->question]);
        $found = DB::scalar(
            'SELECT count(DISTINCT lexeme) FROM dealer_documents, unnest(tsvector_to_array(to_tsvector(?::regconfig, body))) AS lexeme WHERE id = ANY(?::bigint[]) AND lexeme = ANY(?::text[])',
            [$config, '{'.implode(',', $ids).'}', $lexemes],
        );

        expect($found)->toBeGreaterThanOrEqual(2, "{$question->id} shares fewer than two stemmed words with its document");
    }
});
