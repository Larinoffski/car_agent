<?php

namespace App\Modules\Listings\Translation;

use App\Modules\Listings\Models\Listing;
use App\Modules\Listings\Models\ListingTranslation;
use App\Shared\Embedding\EmbeddingHash;

/**
 * The one place that decides what is translated of a listing, the hash that tells whether a stored translation is
 * still current, and what text of a translation is embedded (ADR 0061). Only the title and the description are
 * translated: make, model and year are names and numbers, and body type, transmission and fuel type are columns the
 * searches filter on. The embedded text is the English one without those three attribute words (it is made of what
 * the translation row and the listing hold), so the vector of a translation does not know them beyond what the
 * description says.
 */
final class ListingTranslationText
{
    /**
     * Covers the translator model too, so changing the translator makes every translation stale, not only edited listings.
     */
    public function sourceHash(string $translatorModel, Listing $listing): string
    {
        return EmbeddingHash::of($translatorModel, "{$listing->title}\n{$listing->description}");
    }

    public function embeddingText(Listing $listing, string $title, string $description): string
    {
        return implode("\n", [$title, "{$listing->make} {$listing->model} {$listing->year}", $description]);
    }

    public function embeddingHash(string $embedderModel, Listing $listing, ListingTranslation $translation): string
    {
        return EmbeddingHash::of($embedderModel, $this->embeddingText($listing, $translation->title, $translation->description));
    }
}
