<?php

use App\Modules\Listings\Seeding\Catalogue;
use App\Modules\Listings\Seeding\ListingGenerator;
use App\Shared\Translation\GlossaryTranslator;
use App\Shared\Translation\Language;

/**
 * The glossaries are built from the vocabulary of the listing seeder. This measures how much of the words of the
 * generated titles and descriptions they translate; makes and models are names, and the trims of the seeder are
 * translated words, so only makes and models are left out. The floor is below the measured value (see
 * docs/multilingual.md) so that a new phrase in the seeder without a glossary entry fails here.
 */
it('translates nearly every word of the generated titles and descriptions', function (Language $language) {
    $translator = GlossaryTranslator::fromFiles([
        'fr' => dirname(__DIR__, 3).'/resources/translation/glossary-en-fr.json',
        'es' => dirname(__DIR__, 3).'/resources/translation/glossary-en-es.json',
    ]);

    $names = [];
    foreach (Catalogue::all() as $entry) {
        foreach ([$entry->make, $entry->model] as $name) {
            foreach (preg_split('/[^\p{L}\p{N}\'’-]+/u', mb_strtolower($name)) ?: [] as $token) {
                $names[] = $token;
            }
        }
    }

    $texts = [];
    foreach ((new ListingGenerator(1))->listings(2000, 20) as $row) {
        $texts[] = $row['title'];
        $texts[] = $row['description'];
    }

    $coverage = $translator->coverage($texts, $language, array_values(array_unique($names)));

    expect($coverage['total'])->toBeGreaterThan(50000)
        ->and($coverage['translated'] / $coverage['total'])->toBeGreaterThan(0.98);
})->with([Language::Fr, Language::Es]);
