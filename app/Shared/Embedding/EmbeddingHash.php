<?php

namespace App\Shared\Embedding;

/**
 * The hash that tells whether a stored vector is still current (ADR 0043): SHA-256 over the embedder's model
 * string and the embedded text, so an edit of the text and a change of the model both make it differ.
 */
final class EmbeddingHash
{
    public static function of(string $model, string $text): string
    {
        return hash('sha256', "{$model}\n{$text}");
    }
}
