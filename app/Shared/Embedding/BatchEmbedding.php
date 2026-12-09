<?php

namespace App\Shared\Embedding;

use UnexpectedValueException;

/**
 * The embedding step of every backfill (ADR 0043): one Embedder::embed() call for a batch of texts, run outside
 * any transaction, with the texts that have no word tokens (an all-zero vector, which no vector store accepts)
 * set apart.
 */
final class BatchEmbedding
{
    /**
     * @param  array<int, string>  $texts  Key (a row id) => text.
     * @return array{vectors: array<int, list<float>>, empty: list<int>} The vectors of the texts that have one, and the keys of those that do not.
     */
    public static function embed(Embedder $embedder, array $texts): array
    {
        if ($texts === []) {
            return ['vectors' => [], 'empty' => []];
        }

        $keys = array_keys($texts);
        $embeddings = $embedder->embed(array_values($texts));

        if (count($embeddings) !== count($keys)) {
            throw new UnexpectedValueException(sprintf('The embedder returned %d vectors for %d texts.', count($embeddings), count($keys)));
        }

        $vectors = [];
        $empty = [];
        foreach ($embeddings as $i => $vector) {
            if (array_filter($vector, static fn (float $value): bool => $value !== 0.0) === []) {
                $empty[] = $keys[$i];

                continue;
            }

            $vectors[$keys[$i]] = $vector;
        }

        return ['vectors' => $vectors, 'empty' => $empty];
    }
}
