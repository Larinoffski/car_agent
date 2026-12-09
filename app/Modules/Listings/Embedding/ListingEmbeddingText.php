<?php

namespace App\Modules\Listings\Embedding;

use App\Modules\Listings\Models\Listing;
use App\Shared\Embedding\EmbeddingHash;

/**
 * The one place that decides what text represents a listing for embedding, and the hash that tells whether
 * a stored vector is still current. Price, mileage and status are left out: a vector over words says nothing
 * useful about numbers, and the search filters or sorts on them.
 */
final class ListingEmbeddingText
{
    public function text(Listing $listing): string
    {
        return implode("\n", [
            $listing->title,
            "{$listing->make} {$listing->model} {$listing->year}",
            implode(' ', [
                $this->words($listing->body_type->value),
                $this->words($listing->transmission->value),
                $this->words($listing->fuel_type->value),
            ]),
            $listing->description,
        ]);
    }

    /**
     * Covers the model too, so switching the embedder invalidates every stored vector, not only edited listings.
     */
    public function hash(string $model, string $text): string
    {
        return EmbeddingHash::of($model, $text);
    }

    private function words(string $enumValue): string
    {
        return str_replace('_', ' ', $enumValue);
    }
}
