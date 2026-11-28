<?php

use App\Shared\Embedding\BatchEmbedding;
use App\Shared\Embedding\Embedder;
use App\Shared\Embedding\FakeEmbedder;

it('embeds texts in one call and keeps the keys they came with', function () {
    $embedder = new FakeEmbedder(16);

    $result = BatchEmbedding::embed($embedder, [7 => 'red car', 9 => 'blue car']);

    expect(array_keys($result['vectors']))->toBe([7, 9])
        ->and($result['vectors'][7])->toBe($embedder->embed(['red car'])[0])
        ->and($result['empty'])->toBe([]);
});

it('reports a text that has no word tokens as empty instead of returning its zero vector', function () {
    $result = BatchEmbedding::embed(new FakeEmbedder(16), [1 => 'red car', 2 => '!!!', 3 => '']);

    expect(array_keys($result['vectors']))->toBe([1])
        ->and($result['empty'])->toBe([2, 3]);
});

it('embeds nothing for no texts and does not call the embedder', function () {
    $embedder = new class implements Embedder
    {
        public int $calls = 0;

        public function embed(array $texts): array
        {
            $this->calls++;

            return [];
        }

        public function dimensions(): int
        {
            return 16;
        }

        public function model(): string
        {
            return 'spy';
        }
    };

    expect(BatchEmbedding::embed($embedder, []))->toBe(['vectors' => [], 'empty' => []])
        ->and($embedder->calls)->toBe(0);
});

it('throws when the embedder returns another number of vectors than texts', function () {
    $embedder = new class implements Embedder
    {
        public function embed(array $texts): array
        {
            return [[1.0, 0.0]];
        }

        public function dimensions(): int
        {
            return 2;
        }

        public function model(): string
        {
            return 'short';
        }
    };

    BatchEmbedding::embed($embedder, [1 => 'a', 2 => 'b']);
})->throws(UnexpectedValueException::class, 'returned 1 vectors for 2 texts');
