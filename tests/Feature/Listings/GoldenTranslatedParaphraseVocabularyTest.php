<?php

use App\Modules\Listings\Retrieval\GoldenSet;
use App\Modules\Listings\Retrieval\RelevantListings;
use App\Modules\Listings\Seeding\ListingSeeder;
use App\Shared\Translation\Language;
use App\Shared\Translation\Translator;
use Illuminate\Support\Facades\DB;

/**
 * The paraphrase queries of the French and Spanish golden sets are defined as wording that the glossary does not map
 * onto the translated text: none of their lexemes, with the text search configuration of their language, may occur in
 * the translated title or description of a listing their rule marks relevant (as GoldenParaphraseVocabularyTest does
 * for English). Data: the first 4000 listings of `make seed` (seed 1), translated here with the glossary translator,
 * without embeddings; the check is about words, not vectors.
 */
it('shares no stemmed word between a translated paraphrase query and any listing its rule marks relevant', function (Language $language, string $file) {
    app(ListingSeeder::class)->seed(count: 4000, dealers: 200, seed: 1, chunk: 1000);
    $translator = app(Translator::class);
    $now = now();

    foreach (DB::table('listings')->select('id', 'title', 'description')->orderBy('id')->get()->chunk(500) as $chunk) {
        $texts = $chunk->flatMap(fn (object $row): array => [$row->title, $row->description])->all();
        $translated = $translator->translate($texts, Language::En, $language);
        $rows = [];
        foreach ($chunk->values() as $i => $row) {
            $rows[] = ['listing_id' => $row->id, 'language' => $language->value, 'title' => $translated[2 * $i], 'description' => $translated[2 * $i + 1],
                'source_hash' => str_repeat('0', 64), 'translator_model' => $translator->model($language), 'created_at' => $now, 'updated_at' => $now];
        }
        DB::table('listing_translations')->insert($rows);
    }

    $relevant = app(RelevantListings::class);
    $paraphrases = array_values(array_filter(GoldenSet::load(dirname(__DIR__, 3)."/resources/retrieval/{$file}")->queries, fn ($q) => $q->class === 'paraphrase'));
    expect($paraphrases)->not->toBeEmpty();

    $shared = [];
    foreach ($paraphrases as $query) {
        $ids = $relevant->ids($query);
        expect($ids)->not->toBeEmpty("{$query->id} has no relevant listing");

        $lexemes = DB::scalar('SELECT tsvector_to_array(to_tsvector(?::regconfig, ?))::text', [$language->textSearchConfig(), $query->query]);
        $found = DB::select(
            'SELECT DISTINCT lexeme FROM listing_translations, unnest(tsvector_to_array(search_vector)) AS lexeme WHERE language = ? AND listing_id = ANY(?::bigint[]) AND lexeme = ANY(?::text[]) ORDER BY lexeme',
            [$language->value, '{'.implode(',', $ids).'}', $lexemes],
        );
        if ($found !== []) {
            $shared[$query->id] = array_map(fn (object $row): string => $row->lexeme, $found);
        }
    }

    expect($shared)->toBe([]);
})->with([
    'French' => [Language::Fr, 'golden-queries-fr.json'],
    'Spanish' => [Language::Es, 'golden-queries-es.json'],
]);
