<?php

namespace App\Modules\Agent\Language;

use App\Shared\Translation\Language;

/**
 * Guesses whether a text is English, French or Spanish (ADR 0063). A HEURISTIC, not language identification: it
 * counts the words of the text that are in a short list of stop words and a few car words of each language, and the
 * letters and marks that only one of the languages has (ñ ¿ ¡ á í ó ú for Spanish; à â è ê ë î ï ô û ù ç œ for
 * French; é belongs to both and counts for neither). The language with the most points wins. Words that two of the
 * languages share (la, un, de, en, a, me, no) are in no list.
 *
 * When it is unsure it answers English, the default of the application: no point at all, or a tie for the first
 * place (including French against Spanish). Known failures, which docs/multilingual.md lists: a one-word query that
 * is in no list, a text of names and numbers, a name with a diacritic ("Citroën C3" reads as French), text that
 * mixes languages with about as many words from each, any other language (it is English or one of the two, never
 * "unknown"), and a French or Spanish text whose words are all among the shared ones. It is deterministic, has no
 * state and no model. It exists to choose the language of a search and of a fallback answer by default; the model can
 * set the language of a search itself.
 */
final class LanguageDetector
{
    private const array ENGLISH = [
        'the', 'and', 'is', 'are', 'am', 'was', 'were', 'with', 'for', 'from', 'that', 'this', 'these', 'those', 'have', 'has',
        'had', 'do', 'does', 'did', 'what', 'which', 'who', 'how', 'where', 'when', 'show', 'find', 'want', 'looking', 'need',
        'please', 'any', 'some', 'your', 'you', 'i', 'my', 'we', 'our', 'it', 'its', 'of', 'to', 'in', 'at', 'by', 'an',
        'car', 'cars', 'about', 'than', 'not', 'can', 'could', 'would',
    ];

    private const array FRENCH = [
        'le', 'les', 'une', 'des', 'du', 'et', 'est', 'avec', 'pour', 'je', 'tu', 'vous', 'nous', 'il', 'elle', 'ils', 'sur',
        'dans', 'qui', 'au', 'aux', 'ce', 'cette', 'ces', 'pas', 'plus', 'très', 'ou', 'où', 'mon', 'mes', 'votre', 'vos',
        'cherche', 'cherchez', 'voudrais', 'voiture', 'voitures', 'berline', 'berlines', 'camionnette', 'hayon', 'avez',
        'quelle', 'quel', 'quelles', 'sans', 'deux', 'sont', 'ont', 'montrez', 'moi', 'garantie', 'bonjour',
    ];

    private const array SPANISH = [
        'el', 'los', 'las', 'una', 'unos', 'unas', 'del', 'y', 'es', 'con', 'para', 'por', 'yo', 'usted', 'nosotros', 'busco',
        'buscamos', 'quiero', 'necesito', 'quisiera', 'tengo', 'tiene', 'cuál', 'cuáles', 'qué', 'cómo', 'coche', 'coches',
        'carro', 'camioneta', 'sedán', 'garantía', 'muy', 'más', 'sin', 'mi', 'mis', 'está', 'son', 'hay', 'año', 'hola',
    ];

    /** Letters and marks that only one language has, with the points each is worth. */
    private const array FRENCH_MARKS = ['à' => 1, 'â' => 1, 'è' => 1, 'ê' => 1, 'ë' => 1, 'î' => 1, 'ï' => 1, 'ô' => 1, 'û' => 1, 'ù' => 1, 'ç' => 1, 'œ' => 1];

    private const array SPANISH_MARKS = ['ñ' => 2, '¿' => 2, '¡' => 2, 'á' => 1, 'í' => 1, 'ó' => 1, 'ú' => 1];

    /** English when the text gives no clear answer (see the class comment). */
    public static function detect(string $text): Language
    {
        $text = mb_strtolower($text);
        $words = array_flip(preg_split('/[^\p{L}\p{N}]+/u', $text, flags: PREG_SPLIT_NO_EMPTY) ?: []);
        $letters = array_count_values(mb_str_split($text));

        $scores = [
            Language::En->value => self::count($words, self::ENGLISH),
            Language::Fr->value => self::count($words, self::FRENCH) + self::marks($letters, self::FRENCH_MARKS),
            Language::Es->value => self::count($words, self::SPANISH) + self::marks($letters, self::SPANISH_MARKS),
        ];
        arsort($scores);
        $top = array_values($scores);

        if ($top[0] === 0 || $top[0] === $top[1]) {
            return Language::En;
        }

        return Language::from((string) array_key_first($scores));
    }

    /**
     * @param  array<string, int>  $words  The words of the text as keys.
     * @param  list<string>  $list
     */
    private static function count(array $words, array $list): int
    {
        return count(array_filter($list, static fn (string $word): bool => isset($words[$word])));
    }

    /**
     * @param  array<string|int, int>  $letters  Character => how often it occurs.
     * @param  array<string, int>  $marks
     */
    private static function marks(array $letters, array $marks): int
    {
        $points = 0;
        foreach ($marks as $mark => $weight) {
            $points += ($letters[$mark] ?? 0) * $weight;
        }

        return $points;
    }
}
