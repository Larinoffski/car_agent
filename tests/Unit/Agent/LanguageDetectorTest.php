<?php

use App\Modules\Agent\Language\LanguageDetector;
use App\Shared\Translation\Language;

// A heuristic: stop words and diacritics counted per language. These tests pin what it gets right for typical
// questions of the marketplace and, in the second group, the failures that docs/multilingual.md documents.

it('recognises typical English questions', function (string $text) {
    expect(LanguageDetector::detect($text))->toBe(Language::En);
})->with([
    'I am looking for a family SUV with heated seats',
    'Show me hybrid sedans with adaptive cruise control',
    'What is the warranty on the 2019 Toyota Camry?',
    'Do you have a manual coupe for the weekend?',
]);

it('recognises typical French questions', function (string $text) {
    expect(LanguageDetector::detect($text))->toBe(Language::Fr);
})->with([
    'Je cherche un VUS familial avec des sièges chauffants',
    'Montrez-moi des berlines hybrides avec régulateur de vitesse adaptatif',
    'Quelle est la garantie sur la Toyota Camry 2019 ?',
    'Avez-vous une camionnette diesel pour tirer une remorque et aller sur les chemins de gravier ?',
    'Une voiture électrique à hayon, sans accident',
]);

it('recognises typical Spanish questions', function (string $text) {
    expect(LanguageDetector::detect($text))->toBe(Language::Es);
})->with([
    'Busco un SUV familiar con asientos calefactados',
    'Muéstrame sedanes híbridos con control de crucero adaptativo',
    '¿Cuál es la garantía de la Toyota Camry 2019?',
    'Quiero una camioneta diésel para remolcar y para caminos de grava',
    'Necesito un coche eléctrico sin accidentes',
]);

it('counts the letters and punctuation that only one language has', function () {
    expect(LanguageDetector::detect('camioneta del año'))->toBe(Language::Es)
        ->and(LanguageDetector::detect('¿Toyota?'))->toBe(Language::Es)
        ->and(LanguageDetector::detect('hayon à deux portes'))->toBe(Language::Fr);
});

it('answers English when it is unsure: no signal, or a tie', function (string $text) {
    expect(LanguageDetector::detect($text))->toBe(Language::En);
})->with([
    'empty' => [''],
    'only names and numbers' => ['Toyota RAV4 2019'],
    'a word shared by French and Spanish' => ['la'],
    'a tie between French and Spanish' => ['la voiture busco'],
]);

it('is wrong on short or mixed text, as documented', function () {
    // A French or Spanish query of one word that is not in the lists reads as English.
    expect(LanguageDetector::detect('hybride'))->toBe(Language::En)
        // A name with a diacritic is enough to tip a text that has no stop word.
        ->and(LanguageDetector::detect('Citroën C3'))->toBe(Language::Fr)
        // English words inside a Spanish sentence are outvoted only when the Spanish words are more.
        ->and(LanguageDetector::detect('show me un coche'))->toBe(Language::En);
});

it('is deterministic and ignores letter case', function () {
    expect(LanguageDetector::detect('JE CHERCHE UNE BERLINE'))->toBe(LanguageDetector::detect('je cherche une berline'))
        ->and(LanguageDetector::detect('JE CHERCHE UNE BERLINE'))->toBe(Language::Fr);
});
