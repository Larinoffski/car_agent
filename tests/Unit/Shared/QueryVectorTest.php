<?php

use App\Shared\Embedding\FakeEmbedder;
use App\Shared\Embedding\QueryVector;

it('embeds the text of a query', function () {
    $embedder = new FakeEmbedder(16);

    expect((new QueryVector($embedder))->of('red car'))->toBe($embedder->embed(['red car'])[0]);
});

it('has no vector for a text without word tokens', function () {
    expect((new QueryVector(new FakeEmbedder(16)))->of('!!!'))->toBeNull();
});
