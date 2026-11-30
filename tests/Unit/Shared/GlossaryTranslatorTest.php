<?php

use App\Shared\Translation\GlossaryTranslator;
use App\Shared\Translation\Language;

/** @return array<string, string> */
function glossaryEntries(string $code): array
{
    return glossaryData()[$code];
}

/** @return array<string, array<string, string>> */
function glossaryData(): array
{
    return [
        'es' => [
            'heated seats' => 'asientos calefactados',
            'heated' => 'calentado',
            'seats' => 'asientos',
            'with' => 'con',
            'and' => 'y',
            'a backup camera' => 'una cámara de reversa',
            'suv' => 'SUV',
        ],
        'fr' => [
            'heated seats' => 'sièges chauffants',
            'seats' => 'sièges',
            'with' => 'avec',
            'and' => 'et',
        ],
    ];
}

function glossary(): GlossaryTranslator
{
    return new GlossaryTranslator(glossaryData());
}

it('translates a phrase as a unit before its words', function () {
    expect(glossary()->translate(['heated seats'], Language::En, Language::Es))->toBe(['asientos calefactados'])
        ->and(glossary()->translate(['heated'], Language::En, Language::Es))->toBe(['calentado']);
});

it('prefers the longest phrase', function () {
    expect(glossary()->translate(['with a backup camera and heated seats'], Language::En, Language::Es))
        ->toBe(['con una cámara de reversa y asientos calefactados']);
});

it('keeps the capital of the first letter of what it translates', function () {
    expect(glossary()->translate(['Heated seats. HEATED seats.'], Language::En, Language::Es))->toBe(['Asientos calefactados. Asientos calefactados.']);
});

it('keeps unknown tokens, numbers, punctuation and spacing as they are', function () {
    expect(glossary()->translate(["2019 Zorblax RAV4,  heated seats!\nNew line"], Language::En, Language::Es))
        ->toBe(["2019 Zorblax RAV4,  asientos calefactados!\nNew line"]);
});

it('does not join a phrase across punctuation', function () {
    expect(glossary()->translate(['heated. seats'], Language::En, Language::Es))->toBe(['calentado. asientos']);
});

it('is deterministic and translates a batch in order', function () {
    $texts = ['seats', 'heated seats', '', 'unknown'];

    expect(glossary()->translate($texts, Language::En, Language::Es))->toBe(['asientos', 'asientos calefactados', '', 'unknown'])
        ->and(glossary()->translate($texts, Language::En, Language::Es))->toBe(glossary()->translate($texts, Language::En, Language::Es));
});

it('translates into each language from its own glossary', function () {
    expect(glossary()->translate(['heated seats and seats'], Language::En, Language::Fr))->toBe(['sièges chauffants et sièges'])
        ->and(glossary()->translate(['heated seats and seats'], Language::En, Language::Es))->toBe(['asientos calefactados y asientos']);
});

it('translates only from English, and only into a language it has a glossary for', function (Language $from, Language $to) {
    glossary()->translate(['seats'], $from, $to);
})->with([
    'from Spanish' => [Language::Es, Language::En],
    'English to English' => [Language::En, Language::En],
])->throws(InvalidArgumentException::class, 'no glossary');

it('has a model string per target language that changes with that glossary only', function () {
    $other = new GlossaryTranslator(['es' => ['seats' => 'sillas'], 'fr' => glossaryEntries('fr')]);

    expect(glossary()->model(Language::Es))->toStartWith('glossary-en-es-')
        ->and(glossary()->model(Language::Fr))->toStartWith('glossary-en-fr-')
        ->and($other->model(Language::Es))->not->toBe(glossary()->model(Language::Es))
        ->and($other->model(Language::Fr))->toBe(glossary()->model(Language::Fr));
});

it('counts the word tokens that the glossary translated, leaving numbers and ignored words out', function () {
    $coverage = glossary()->coverage(['2019 Zorblax with heated seats and Toyota'], Language::Es, ignore: ['toyota']);

    // zorblax is not known; "with", "heated seats" (a phrase of two words) and "and" are.
    expect($coverage)->toBe(['translated' => 4, 'total' => 5]);
});

it('loads the committed glossaries', function () {
    $translator = GlossaryTranslator::fromFiles([
        'fr' => dirname(__DIR__, 3).'/resources/translation/glossary-en-fr.json',
        'es' => dirname(__DIR__, 3).'/resources/translation/glossary-en-es.json',
    ]);

    expect($translator->translate(['heated seats'], Language::En, Language::Es))->toBe(['asientos calefactados'])
        ->and($translator->translate(['heated seats'], Language::En, Language::Fr))->toBe(['sièges chauffants']);
});

it('refuses a glossary key that is not in the normalised form, or is duplicated once normalised', function (array $entries) {
    $path = tempnam(sys_get_temp_dir(), 'glossary');
    file_put_contents($path, json_encode(['entries' => $entries]));

    try {
        GlossaryTranslator::fromFiles(['fr' => $path]);
    } finally {
        unlink($path);
    }
})->with([
    'uppercase' => [['Heated seats' => 'sièges chauffants']],
    'a duplicate once normalised' => [['heated seats' => 'a', 'Heated Seats' => 'b']],
    'double space' => [['heated  seats' => 'sièges chauffants']],
    'trailing space' => [['seats ' => 'sièges']],
])->throws(InvalidArgumentException::class, 'not normalised');
