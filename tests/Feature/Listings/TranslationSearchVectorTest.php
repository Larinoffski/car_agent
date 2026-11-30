<?php

use App\Modules\Listings\Models\Listing;
use App\Modules\Listings\Models\ListingTranslation;
use App\Shared\Translation\Language;
use App\Shared\VectorStore\VectorStore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** A translation row of a new listing. */
function translationOf(string $language, string $title, string $description, ?Listing $listing = null): ListingTranslation
{
    return ListingTranslation::query()->create([
        'listing_id' => ($listing ?? Listing::factory()->create())->id,
        'language' => $language,
        'title' => $title,
        'description' => $description,
        'source_hash' => str_repeat('a', 64),
        'translator_model' => 'test-translator',
    ]);
}

/** Ids of the translation rows whose search_vector matches a plain tsquery of the given configuration. */
function translationMatches(string $config, string $terms): array
{
    return array_map(
        fn (object $row): int => $row->id,
        DB::select("SELECT id FROM listing_translations WHERE search_vector @@ plainto_tsquery('{$config}', ?) ORDER BY id", [$terms]),
    );
}

it('builds the search_vector of a French row with the French configuration', function () {
    $row = translationOf('fr', '2019 Toyota Camry', 'Berlines confortables avec sièges chauffants.');

    // "berline" is the French stem of "berlines", "siège" of "sièges".
    expect(translationMatches('french', 'berline'))->toBe([$row->id])
        ->and(translationMatches('french', 'siège chauffant'))->toBe([$row->id]);
});

it('builds the search_vector of a Spanish row with the Spanish configuration', function () {
    $row = translationOf('es', '2019 Toyota Camry', 'Cabinas espaciosas con asientos calefactados.');

    expect(translationMatches('spanish', 'asiento calefactado'))->toBe([$row->id])
        ->and(translationMatches('spanish', 'cabina'))->toBe([$row->id]);
});

it('picks the configuration per row from its language, in one column', function () {
    $fr = translationOf('fr', 'Titre', 'chevaux');
    $es = translationOf('es', 'Titulo', 'caballos');

    // The stem of the row's own language, not of the other one: "chevaux" is cheval in French, "caballos" is caball in Spanish.
    expect(translationMatches('french', 'cheval'))->toBe([$fr->id])
        ->and(translationMatches('spanish', 'caballo'))->toBe([$es->id]);
});

it('weights the title above the description', function () {
    translationOf('fr', 'zephyr', 'texte');
    translationOf('fr', 'titre', 'zephyr');

    $weights = collect(DB::select('SELECT search_vector::text AS v FROM listing_translations ORDER BY id'))
        ->map(fn (object $row): string => preg_match("/'zephyr':\d+([A-D]?)/", $row->v, $m) === 1 ? ($m[1] ?: 'D') : '?')
        ->all();

    expect($weights)->toBe(['A', 'C']);
});

it('has a generation expression that names the configuration of each target language', function () {
    $expression = (string) DB::scalar(<<<'SQL'
        SELECT pg_get_expr(d.adbin, d.adrelid) FROM pg_attrdef d
        JOIN pg_attribute a ON a.attrelid = d.adrelid AND a.attnum = d.adnum
        WHERE d.adrelid = 'listing_translations'::regclass AND a.attname = 'search_vector'
        SQL);

    // A migration fixes the configurations for good, so the table has to agree with Language::textSearchConfig().
    foreach (Language::targets() as $language) {
        expect($expression)->toContain("'{$language->value}'")->toContain("'{$language->textSearchConfig()}'::regconfig");
    }
});

it('allows one translation per listing and language', function () {
    $listing = Listing::factory()->create();
    translationOf('fr', 'a', 'b', $listing);
    translationOf('es', 'a', 'b', $listing);

    // A savepoint, so that the failed statement does not abort the transaction of the test.
    expect(fn () => DB::transaction(fn () => translationOf('fr', 'c', 'd', $listing)))->toThrow(QueryException::class)
        ->and(ListingTranslation::query()->count())->toBe(2);
});

it('is deleted with its listing', function () {
    $listing = Listing::factory()->create();
    translationOf('fr', 'a', 'b', $listing);

    $listing->delete();

    expect(ListingTranslation::query()->count())->toBe(0);
});

it('has an embedding column that the vector store can fill', function () {
    $row = translationOf('fr', 'a', 'b');
    $vector = array_fill(0, config()->integer('embedding.dimensions'), 0.5);

    app(VectorStore::class)->upsert('listing_translations', (string) $row->id, $vector);

    expect(DB::table('listing_translations')->whereNotNull('embedding')->count())->toBe(1);
});
