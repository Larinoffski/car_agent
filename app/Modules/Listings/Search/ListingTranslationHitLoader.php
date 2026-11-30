<?php

namespace App\Modules\Listings\Search;

use App\Modules\Listings\Models\ListingTranslation;

/**
 * Turns ranked translation ids into hits: one query for the translations, one for their listings and one for the
 * dealers, however many hits there are, and never a vector column.
 */
final class ListingTranslationHitLoader
{
    /**
     * @param  array<int, float>  $scores  Translation id => score, in result order.
     * @return list<ListingSearchHit>
     */
    public function load(array $scores): array
    {
        if ($scores === []) {
            return [];
        }

        $translations = ListingTranslation::query()
            ->withoutEmbedding()
            ->with(['listing' => fn ($query) => $query->withoutEmbedding(), 'listing.dealer'])
            ->whereIn('id', array_keys($scores))
            ->get()
            ->keyBy('id');

        $hits = [];
        foreach ($scores as $id => $score) {
            $translation = $translations->get($id);

            // Gone between the ranking query and this one.
            if ($translation !== null && $translation->listing !== null) {
                $hits[] = new ListingSearchHit($translation->listing, $score, $translation);
            }
        }

        return $hits;
    }
}
