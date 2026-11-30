<?php

namespace App\Shared\Embedding;

use App\Shared\StandIn;

/**
 * Deterministic and offline: every word is feature-hashed with a sign and the vector is L2-normalised.
 * Texts sharing words get a higher cosine similarity; the closeness is lexical, not semantic.
 * A text without word tokens gets an all-zero vector (not normalisable): callers must skip such texts, since
 * VectorStore implementations reject a zero vector.
 */
final class FakeEmbedder implements Embedder, StandIn
{
    public function __construct(private readonly int $dimensions) {}

    public function embed(array $texts): array
    {
        return array_map($this->vectorFor(...), $texts);
    }

    public function dimensions(): int
    {
        return $this->dimensions;
    }

    public function model(): string
    {
        return 'fake-hash-v1';
    }

    /**
     * @return list<float>
     */
    private function vectorFor(string $text): array
    {
        $vector = array_fill(0, $this->dimensions, 0.0);

        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($text), $matches);
        foreach ($matches[0] as $token) {
            $hash = crc32($token) & 0xFFFFFFFF;
            $vector[$hash % $this->dimensions] += ((crc32("sign:{$token}") & 0xFFFFFFFF) & 1) === 1 ? 1.0 : -1.0;
        }

        $norm = sqrt(array_sum(array_map(static fn (float $v): float => $v * $v, $vector)));
        if ($norm === 0.0) {
            return array_values($vector);
        }

        return array_values(array_map(static fn (float $v): float => $v / $norm, $vector));
    }
}
