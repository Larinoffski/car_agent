<?php

return [

    /*
    | Translator implementation (ADR 0022, 0062): glossary (a deterministic, offline MOCK of machine translation,
    | no service or secret), llm (stub).
    */
    'provider' => env('TRANSLATION_PROVIDER', 'glossary'),

    /*
    | The glossary of each target language of the glossary translator: language code => file. English is the source
    | language (App\Shared\Translation\Language); a language that is not listed here cannot be translated into.
    */
    'glossaries' => [
        'fr' => resource_path('translation/glossary-en-fr.json'),
        'es' => resource_path('translation/glossary-en-es.json'),
    ],

];
