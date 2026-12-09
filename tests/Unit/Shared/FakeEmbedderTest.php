<?php

use App\Shared\Embedding\FakeEmbedder;

function cosine(array $a, array $b): float
{
    return array_sum(array_map(fn (float $x, float $y) => $x * $y, $a, $b));
}

it('is deterministic', function () {
    $embedder = new FakeEmbedder(256);

    expect($embedder->embed(['red sedan with leather seats']))->toBe($embedder->embed(['red sedan with leather seats']))
        ->and((new FakeEmbedder(256))->embed(['red sedan']))->toBe($embedder->embed(['red sedan']));
});

it('returns one vector of the configured dimensions per text', function () {
    $embedder = new FakeEmbedder(64);
    $vectors = $embedder->embed(['one', 'two words', '']);

    expect($embedder->dimensions())->toBe(64)
        ->and($embedder->model())->toBe('fake-hash-v1')
        ->and($vectors)->toHaveCount(3)
        ->each->toHaveCount(64);
});

it('returns unit-length vectors', function () {
    $vector = (new FakeEmbedder(256))->embed(['a family car with a big trunk'])[0];

    expect(sqrt(cosine($vector, $vector)))->toEqualWithDelta(1.0, 1e-9);
});

it('ignores case and punctuation', function () {
    $embedder = new FakeEmbedder(256);

    expect($embedder->embed(['Red SEDAN!']))->toBe($embedder->embed(['red sedan']));
});

it('puts texts sharing words closer than unrelated ones', function () {
    [$query, $similar, $unrelated] = (new FakeEmbedder(256))->embed([
        'cheap diesel family estate',
        'diesel family estate with towbar',
        'electric sports coupe with launch control',
    ]);

    expect(cosine($query, $similar))->toBeGreaterThan(cosine($query, $unrelated));
});

it('returns a zero vector for a text without tokens', function (string $text) {
    $vector = (new FakeEmbedder(8))->embed([$text])[0];

    expect($vector)->toBe(array_fill(0, 8, 0.0));
})->with(['empty' => [''], 'punctuation only' => ['!?, -']]);
