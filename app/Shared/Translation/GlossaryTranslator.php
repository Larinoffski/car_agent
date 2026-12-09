<?php

namespace App\Shared\Translation;

use App\Shared\StandIn;
use InvalidArgumentException;

/**
 * A MOCK of machine translation (ADR 0062), not a translator. It translates English into each target language word
 * by word and phrase by phrase from a committed glossary per language (resources/translation/glossary-en-fr.json,
 * glossary-en-es.json) and keeps every token it does not know. The output is NOT fluent French or Spanish: there is
 * no grammar, so articles and adjectives do not agree, word order is the English one where the glossary has no
 * phrase for it, and a word has one translation whatever the context. It exists so that the pipeline (translate at
 * write time, full-text in the language, cross-language retrieval) can run and be measured offline, without a
 * provider. It is deterministic and holds no state.
 *
 * Matching: the text is cut into word tokens (letters and digits, joined by hyphens or apostrophes inside a word) and
 * the rest (spaces, punctuation, separators of numbers), which is copied as it is. At each word the longest glossary
 * entry that starts there wins, where the words of an entry are separated by whitespace only in the text. Keys of a
 * glossary are lowercase; when the source starts with a capital letter, so does the translation.
 */
final class GlossaryTranslator implements StandIn, Translator
{
    private const string WORD = "/[\\p{L}\\p{N}]+(?:['’-][\\p{L}\\p{N}]+)*/u";

    /** @var array<string, int> Target language code => the number of words of its longest entry. */
    private array $longest = [];

    /**
     * @param  array<string, array<string, string>>  $glossaries  Target language code => (lowercase English word or phrase => translation).
     */
    public function __construct(private readonly array $glossaries)
    {
        foreach ($glossaries as $code => $entries) {
            $this->longest[$code] = $entries === [] ? 1 : max(array_map(static fn (string $key): int => substr_count($key, ' ') + 1, array_keys($entries)));
        }
    }

    /**
     * @param  array<string, string>  $paths  Target language code => path of its glossary file.
     */
    public static function fromFiles(array $paths): self
    {
        $glossaries = [];
        foreach ($paths as $code => $path) {
            $json = is_file($path) ? file_get_contents($path) : false;
            $data = $json === false ? null : json_decode($json, true);
            $entries = is_array($data) ? ($data['entries'] ?? null) : null;

            if (! is_array($entries) || array_filter($entries, 'is_string') !== $entries) {
                throw new InvalidArgumentException("Cannot read the glossary [{$path}]: it needs an object [entries] of strings.");
            }

            // A key other than its own normal form can never match. It also covers a duplicate after normalisation:
            // JSON keys are unique as written, so two spellings of one key cannot both be normalised.
            foreach (array_keys($entries) as $key) {
                if ($key !== self::normalise((string) $key)) {
                    throw new InvalidArgumentException("The glossary [{$path}] has a key that is not normalised (lowercase, single spaces): [{$key}].");
                }
            }

            /** @var array<string, string> $entries */
            $glossaries[$code] = $entries;
        }

        return new self($glossaries);
    }

    public function translate(array $texts, Language $from, Language $to): array
    {
        $this->assertSupported($from, $to);

        return array_map(fn (string $text): string => $this->translateText($text, $to)[0], $texts);
    }

    /** A hash of the glossary of the target language: editing it makes the stored translations into that language stale. */
    public function model(Language $to): string
    {
        $this->assertSupported(Language::En, $to);

        return "glossary-en-{$to->value}-".substr(hash('sha256', (string) json_encode($this->glossaries[$to->value], JSON_UNESCAPED_UNICODE)), 0, 8);
    }

    /**
     * How much of the words of the texts the glossary knows: tokens that contain a letter, those that an entry
     * translated against all of them. Numbers are not counted; `$ignore` (lowercase tokens, such as makes and
     * models, which are names and not words to translate) is counted on neither side.
     *
     * @param  list<string>  $texts
     * @param  list<string>  $ignore
     * @return array{translated: int, total: int}
     */
    public function coverage(array $texts, Language $to, array $ignore = []): array
    {
        $this->assertSupported(Language::En, $to);
        $ignored = array_flip($ignore);
        $translated = $total = 0;
        foreach ($texts as $text) {
            [, $t, $n] = $this->translateText($text, $to, $ignored);
            $translated += $t;
            $total += $n;
        }

        return ['translated' => $translated, 'total' => $total];
    }

    private function assertSupported(Language $from, Language $to): void
    {
        if ($from !== Language::En || ! isset($this->glossaries[$to->value])) {
            throw new InvalidArgumentException("The glossary translator has no glossary from {$from->label()} to {$to->label()}.");
        }
    }

    /**
     * @param  array<string, int>|null  $ignored  When given, the tokens are counted as well (see coverage()).
     * @return array{string, int, int} The translation, the word tokens translated, the word tokens counted.
     */
    private function translateText(string $text, Language $to, ?array $ignored = null): array
    {
        $entries = $this->glossaries[$to->value];
        $longest = $this->longest[$to->value];
        $translated = $total = 0;

        preg_match_all(self::WORD, $text, $matches, PREG_OFFSET_CAPTURE);
        /** @var list<array{string, int}> $words */
        $words = $matches[0];
        $out = '';
        $position = 0;

        for ($i = 0, $n = count($words); $i < $n;) {
            [$word, $offset] = $words[$i];
            $out .= substr($text, $position, $offset - $position);

            $length = $this->matchAt($entries, $longest, $text, $words, $i);
            $end = $words[$i + $length - 1][1] + strlen($words[$i + $length - 1][0]);
            $source = substr($text, $offset, $end - $offset);
            $key = $this->key($source);

            $known = isset($entries[$key]);
            $out .= $known ? $this->capitalise($entries[$key], $source) : $source;
            $span = $known ? $length : 1;

            if ($ignored !== null) {
                for ($j = $i; $j < $i + $span; $j++) {
                    $token = mb_strtolower($words[$j][0]);
                    if (preg_match('/\p{L}/u', $token) === 1 && ! isset($ignored[$token])) {
                        $total++;
                        $translated += $known ? 1 : 0;
                    }
                }
            }

            $position = $known ? $end : $offset + strlen($word);
            $i += $span;
        }

        return [$out.substr($text, $position), $translated, $total];
    }

    /**
     * The number of words of the longest glossary entry that starts at word $i (1 when none does).
     *
     * @param  array<string, string>  $entries
     * @param  list<array{string, int}>  $words
     */
    private function matchAt(array $entries, int $longest, string $text, array $words, int $i): int
    {
        for ($length = min($longest, count($words) - $i); $length > 1; $length--) {
            $start = $words[$i][1];
            $end = $words[$i + $length - 1][1] + strlen($words[$i + $length - 1][0]);

            if (isset($entries[$this->key(substr($text, $start, $end - $start))]) && $this->onlySpaces($text, $words, $i, $length)) {
                return $length;
            }
        }

        return 1;
    }

    /** @param  list<array{string, int}>  $words */
    private function onlySpaces(string $text, array $words, int $i, int $length): bool
    {
        for ($j = $i; $j < $i + $length - 1; $j++) {
            $gapStart = $words[$j][1] + strlen($words[$j][0]);
            if (preg_match('/\A\s+\z/', substr($text, $gapStart, $words[$j + 1][1] - $gapStart)) !== 1) {
                return false;
            }
        }

        return true;
    }

    /** Lowercase, whitespace collapsed to one space: the form of a glossary key. */
    private function key(string $source): string
    {
        return self::normalise($source);
    }

    private static function normalise(string $source): string
    {
        return trim(mb_strtolower((string) preg_replace('/\s+/', ' ', $source)));
    }

    private function capitalise(string $translation, string $source): string
    {
        $first = mb_substr($source, 0, 1);

        return $first !== mb_strtolower($first) && $translation !== ''
            ? mb_strtoupper(mb_substr($translation, 0, 1)).mb_substr($translation, 1)
            : $translation;
    }
}
