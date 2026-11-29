<?php

namespace App\Shared\Translation;

use App\Shared\DriverNotImplemented;

/**
 * Stub: selected by TRANSLATION_PROVIDER=llm, fails loudly when used (ADR 0022).
 */
final class LlmTranslator implements Translator
{
    public function translate(array $texts, Language $from, Language $to): array
    {
        throw DriverNotImplemented::for('the translator', 'llm');
    }

    public function model(Language $to): string
    {
        throw DriverNotImplemented::for('the translator', 'llm');
    }
}
