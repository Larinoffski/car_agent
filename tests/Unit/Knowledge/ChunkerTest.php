<?php

use App\Modules\Knowledge\Chunking\Chunk;
use App\Modules\Knowledge\Chunking\Chunker;

/** A body of $count numbered sentences of about 45 characters, in paragraphs of four. */
function proseBody(int $count): string
{
    $paragraphs = [];
    for ($i = 1; $i <= $count; $i++) {
        $sentence = "Sentence number {$i} says something useful.";
        $paragraphs[intdiv($i - 1, 4)][] = $sentence;
    }

    return implode("\n\n", array_map(fn (array $p): string => implode(' ', $p), $paragraphs));
}

function chunkBody(string $body, int $size, int $overlap): array
{
    return (new Chunker($size, $overlap))->chunk($body);
}

/** Every invariant of the chunker that holds for any input; $size is the limit unless a single word is longer. */
function expectInvariants(string $body, array $chunks, int $size): void
{
    $length = mb_strlen($body);

    foreach ($chunks as $i => $chunk) {
        /** @var Chunk $chunk */
        expect($chunk->position)->toBe($i)
            ->and(mb_substr($body, $chunk->start, $chunk->end - $chunk->start))->toBe($chunk->content)
            ->and($chunk->content)->toBe(trim($chunk->content))
            ->and($chunk->content)->not->toBe('')
            ->and(mb_strlen($chunk->content))->toBeLessThanOrEqual($size);

        // Never inside a word: the characters just outside the chunk are whitespace or the end of the text.
        if ($chunk->start > 0) {
            expect(mb_substr($body, $chunk->start - 1, 1))->toMatch('/^\s$/u');
        }
        if ($chunk->end < $length) {
            expect(mb_substr($body, $chunk->end, 1))->toMatch('/^\s$/u');
        }

        if ($i > 0) {
            expect($chunk->start)->toBeGreaterThan($chunks[$i - 1]->start)
                ->and($chunk->end)->toBeGreaterThan($chunks[$i - 1]->end);
            // Nothing between two chunks except white space: the chunks cover the whole text.
            $gap = $chunk->start - $chunks[$i - 1]->end;
            if ($gap > 0) {
                expect(preg_replace('/\s+/u', '', mb_substr($body, $chunks[$i - 1]->end, $gap)))->toBe('');
            }
        }
    }

    if ($chunks !== []) {
        expect($chunks[0]->start)->toBe($length - mb_strlen(ltrim($body)))
            ->and($chunks[array_key_last($chunks)]->end)->toBe(mb_strlen(rtrim($body)));
    }
}

it('yields no chunk for an empty or whitespace-only body', function (string $body) {
    expect(chunkBody($body, 100, 20))->toBe([]);
})->with(['', ' ', "\n\n  \t\n", "\u{00A0}"]);

it('yields one chunk for a body shorter than the chunk size, with the surrounding white space left out', function () {
    $chunks = chunkBody("  Short text. Two sentences.\n", 100, 20);

    expect($chunks)->toHaveCount(1)
        ->and($chunks[0]->content)->toBe('Short text. Two sentences.')
        ->and($chunks[0]->position)->toBe(0)
        ->and($chunks[0]->start)->toBe(2)
        ->and($chunks[0]->end)->toBe(28);
});

it('yields one chunk for a body exactly as long as the chunk size', function () {
    $body = str_repeat('word ', 19).'word';

    expect(mb_strlen($body))->toBe(99);
    expect(chunkBody($body, 99, 10))->toHaveCount(1);
    expect(chunkBody($body, 98, 10))->toHaveCount(2);
});

it('keeps the invariants for several sizes and overlaps', function (int $size, int $overlap) {
    $body = proseBody(40);
    $chunks = chunkBody($body, $size, $overlap);

    expect(count($chunks))->toBeGreaterThan(1);
    expectInvariants($body, $chunks, $size);
})->with([[100, 0], [100, 40], [200, 50], [400, 100], [900, 150]]);

it('ends chunks at sentence boundaries when whole sentences fit', function () {
    $chunks = chunkBody(proseBody(40), 200, 0);

    foreach ($chunks as $chunk) {
        expect($chunk->content)->toEndWith('.')->and($chunk->content)->toStartWith('Sentence');
    }
});

it('repeats whole trailing sentences, at most the overlap long, at the start of the next chunk', function () {
    $body = proseBody(40);
    $chunks = chunkBody($body, 200, 100);

    foreach ($chunks as $i => $chunk) {
        if ($i === 0) {
            continue;
        }
        $previous = $chunks[$i - 1];
        $shared = $previous->end - $chunk->start;

        expect($shared)->toBeGreaterThan(0)->toBeLessThanOrEqual(100)
            ->and($chunk->content)->toStartWith('Sentence')
            ->and(str_starts_with($chunk->content, mb_substr($previous->content, -$shared)))->toBeTrue();
    }
});

it('does not overlap when the overlap is zero', function () {
    $chunks = chunkBody(proseBody(40), 200, 0);

    foreach ($chunks as $i => $chunk) {
        if ($i > 0) {
            expect($chunk->start)->toBeGreaterThanOrEqual($chunks[$i - 1]->end);
        }
    }
});

it('always moves forward, even when the overlap is as large as a chunk allows', function () {
    $body = proseBody(40);
    $chunks = chunkBody($body, 200, 199);

    expectInvariants($body, $chunks, 200);
});

it('treats a blank line as a boundary, so a heading without a full stop is not glued to the next sentence', function () {
    $body = "## Warranty terms\n\nThe powertrain is covered for 60 months.";
    $chunks = chunkBody($body, 25, 0);

    expect(array_map(fn (Chunk $c): string => $c->content, $chunks))->toBe(['## Warranty terms', 'The powertrain is covered', 'for 60 months.']);
});

it('splits a sentence longer than the chunk size at word boundaries', function () {
    $body = implode(' ', array_map(fn (int $i): string => "word{$i}", range(1, 60)));
    $chunks = chunkBody($body, 50, 0);

    expect(count($chunks))->toBeGreaterThan(5);
    expectInvariants($body, $chunks, 50);
});

it('keeps a word that is longer than the chunk size whole, in a chunk of its own that exceeds the size', function () {
    $url = 'https://example.test/'.str_repeat('a', 60);
    $body = "See {$url} for details. Thanks.";
    $chunks = chunkBody($body, 30, 0);

    $contents = array_map(fn (Chunk $c): string => $c->content, $chunks);

    expect($contents)->toContain($url)
        ->and(implode(' ', $contents))->toBe($body);
});

it('counts offsets in characters, not bytes, for multi-byte text', function () {
    $body = 'Café Müller предлагает гарантию на 5 лет. 日本語のテキストもあります。 Rocket 🚗🚙 ride is free. '
        .str_repeat('Ünïcödé séntence ñumber one. ', 12);
    $chunks = chunkBody($body, 120, 40);

    expect(strlen($body))->toBeGreaterThan(mb_strlen($body))
        ->and(count($chunks))->toBeGreaterThan(2);
    expectInvariants($body, $chunks, 120);
});

it('treats CRLF line breaks like LF', function () {
    $body = "First paragraph here.\r\n\r\nSecond paragraph here.\r\n\r\nThird paragraph here.";
    $chunks = chunkBody($body, 25, 0);

    expect(array_map(fn (Chunk $c): string => $c->content, $chunks))->toBe(['First paragraph here.', 'Second paragraph here.', 'Third paragraph here.']);
    expectInvariants($body, $chunks, 25);
});

it('is deterministic', function () {
    $body = proseBody(30);

    expect(chunkBody($body, 150, 40))->toEqual(chunkBody($body, 150, 40));
});

it('rejects a size below 1, a negative overlap and an overlap that is not smaller than the size', function (int $size, int $overlap) {
    new Chunker($size, $overlap);
})->with([[0, 0], [100, -1], [100, 100], [100, 150]])->throws(InvalidArgumentException::class);

it('names its parameters as size:overlap, which is what a document records about how it was chunked', function () {
    expect((new Chunker(800, 100))->signature())->toBe('800:100');
});

it('treats Unicode white space as a word and a line boundary: no-break space and the line separator U+2028', function () {
    $body = "First sentence here.\u{00A0}Second sentence here.\u{2028}\u{2028}Heading without a stop\u{00A0}and more words follow.";
    $chunks = chunkBody($body, 25, 0);

    expect(array_map(fn (Chunk $c): string => $c->content, $chunks))->toBe(['First sentence here.', 'Second sentence here.', 'Heading without a stop', 'and more words follow.']);
    expectInvariants($body, $chunks, 25);
});

it('chunks a large multi-byte body in linear time', function () {
    $body = str_repeat('Ünïcödé séntence ñumber one. 日本語のテキスト Rocket 🚗 ride is free. ', 4000);

    expect(strlen($body))->toBeGreaterThan(300_000);

    $started = microtime(true);
    $chunks = chunkBody($body, 400, 100);
    $seconds = microtime(true) - $started;

    expect(count($chunks))->toBeGreaterThan(500)
        ->and($seconds)->toBeLessThan(1.0)
        ->and(mb_substr($body, $chunks[500]->start, $chunks[500]->end - $chunks[500]->start))->toBe($chunks[500]->content);
});

it('refuses a body that is not valid UTF-8', function () {
    chunkBody("Valid start. \xC3\x28 broken.", 100, 20);
})->throws(InvalidArgumentException::class, 'not valid UTF-8');
