<?php

namespace App\Shared\Translation;

/**
 * Translates texts from one language to another (ADR 0022, 0032, 0062). Provider-neutral: a batch of texts in, the
 * same number of texts out, and a model string stored next to every translation so that a change of translator
 * makes the stored translations stale (see App\Shared\Embedding\Embedder::model(), the same convention).
 */
interface Translator
{
    /**
     * @param  list<string>  $texts
     * @return list<string> One translation per text, in order.
     */
    public function translate(array $texts, Language $from, Language $to): array;

    /** Version string of the translator for translations into $to, e.g. "glossary-en-es-1a2b3c4d". */
    public function model(Language $to): string;
}
