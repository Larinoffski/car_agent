<?php

namespace App\Modules\Knowledge\Chunking;

use InvalidArgumentException;

/**
 * Splits a document body into chunks of at most `size` characters that overlap by at most `overlap` characters,
 * at sentence boundaries (ADR 0049). It is the only place that decides where a chunk starts and ends.
 *
 * - A sentence ends at a word that ends with `.`, `!` or `?` (optionally followed by closing quotes or
 *   brackets), and at a blank line, so a heading or a list item between blank lines is a unit of its own.
 *   A full stop inside an abbreviation also ends a "sentence"; the boundary is then a little early, never wrong
 *   about the text.
 * - A chunk is whole units (sentences) packed greedily up to `size`. A sentence longer than `size` is cut into
 *   groups of whole words. A word is a run of non-white-space characters and is never cut: a word longer than
 *   `size` becomes a chunk of its own that exceeds it.
 * - The next chunk starts at the earliest sentence that begins at most `overlap` characters before the end of
 *   the previous chunk and that still leaves room for the sentence after it, so the overlap is whole sentences,
 *   possibly none, and every chunk ends later than the one before.
 * - Offsets are in characters (code points), and a chunk is exactly the body between its offsets, without
 *   leading or trailing white space.
 *
 * Pure and deterministic: the same body and parameters always give the same chunks.
 */
final class Chunker
{
    public function __construct(private readonly int $size, private readonly int $overlap)
    {
        if ($size < 1 || $overlap < 0 || $overlap >= $size) {
            throw new InvalidArgumentException("The chunk size must be at least 1 and the overlap at least 0 and smaller than the size, got size {$size} and overlap {$overlap}.");
        }
    }

    /** The parameters as "size:overlap": what a document records about how its chunks were cut. */
    public function signature(): string
    {
        return "{$this->size}:{$this->overlap}";
    }

    /** @return list<Chunk> */
    public function chunk(string $body): array
    {
        $units = $this->units($this->words($body), $body);
        $count = count($units);
        $chunks = [];
        $first = 0;

        while ($first < $count) {
            $last = $first;
            while ($last + 1 < $count && $units[$last + 1][1] - $units[$first][0] <= $this->size) {
                $last++;
            }

            $chunks[] = new Chunk(
                count($chunks),
                mb_substr($body, $units[$first][0], $units[$last][1] - $units[$first][0]),
                $units[$first][0],
                $units[$last][1],
            );

            if ($last === $count - 1) {
                break;
            }

            $first = $this->nextStart($units, $first, $last);
        }

        return $chunks;
    }

    /**
     * The first unit of the next chunk: the earliest one after $first that starts within the overlap of the end of
     * unit $last and still lets unit $last + 1 fit into the chunk; $last + 1 itself when there is none.
     *
     * @param  list<array{int, int}>  $units
     */
    private function nextStart(array $units, int $first, int $last): int
    {
        for ($candidate = $first + 1; $candidate <= $last; $candidate++) {
            if ($units[$last][1] - $units[$candidate][0] <= $this->overlap && $units[$last + 1][1] - $units[$candidate][0] <= $this->size) {
                return $candidate;
            }
        }

        return $last + 1;
    }

    /**
     * The words of the body with their character offsets.
     *
     * @return list<array{int, int, string}> start, end (exclusive), the word as it is in the text, plus nothing else
     */
    private function words(string $body): array
    {
        preg_match_all('/\S+/u', $body, $matches, PREG_OFFSET_CAPTURE);

        $words = [];
        $byte = 0;
        $char = 0;
        foreach ($matches[0] as [$word, $wordByte]) {
            $char += mb_strlen(substr($body, $byte, $wordByte - $byte));
            $length = mb_strlen($word);
            $words[] = [$char, $char + $length, $word];
            $char += $length;
            $byte = $wordByte + strlen($word);
        }

        return $words;
    }

    /**
     * Sentences as [start, end) character ranges, a sentence longer than the size already cut into word groups.
     *
     * @param  list<array{int, int, string}>  $words
     * @return list<array{int, int}>
     */
    private function units(array $words, string $body): array
    {
        $units = [];
        $sentenceStart = 0;

        foreach ($words as $i => [, , $word]) {
            $next = $words[$i + 1] ?? null;

            if ($next !== null && ! $this->endsSentence($word, mb_substr($body, $words[$i][1], $next[0] - $words[$i][1]))) {
                continue;
            }

            foreach ($this->fit($words, $sentenceStart, $i) as $unit) {
                $units[] = $unit;
            }
            $sentenceStart = $i + 1;
        }

        return $units;
    }

    private function endsSentence(string $word, string $gap): bool
    {
        return preg_match('/[.!?]["\'’”)\]]*$/u', $word) === 1 || preg_match('/\R\s*\R/u', $gap) === 1;
    }

    /**
     * One range for the sentence made of the words $from to $to that fits, else groups of whole words that each
     * fit (a single word may not).
     *
     * @param  list<array{int, int, string}>  $words
     * @return list<array{int, int}>
     */
    private function fit(array $words, int $from, int $to): array
    {
        $start = $words[$from][0];

        if ($words[$to][1] - $start <= $this->size) {
            return [[$start, $words[$to][1]]];
        }

        $groups = [];
        $groupStart = $start;
        $groupEnd = $words[$from][1];
        for ($i = $from + 1; $i <= $to; $i++) {
            if ($words[$i][1] - $groupStart > $this->size) {
                $groups[] = [$groupStart, $groupEnd];
                $groupStart = $words[$i][0];
            }
            $groupEnd = $words[$i][1];
        }
        $groups[] = [$groupStart, $groupEnd];

        return $groups;
    }
}
