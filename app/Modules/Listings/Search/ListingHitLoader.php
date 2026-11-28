<?php

namespace App\Modules\Listings\Search;

use App\Modules\Listings\Models\Listing;

/**
 * Turns ranked listing ids into hits: one query for the listings (never the embedding column) and one for
 * their dealers, however many hits there are.
 */
final class ListingHitLoader
{
    /**
     * @param  array<int, float>  $scores  Listing id => score, in result order.
     * @return list<ListingSearchHit>
     */
    public function load(array $scores): array
    {
        if ($scores === []) {
            return [];
        }

        $listings = Listing::query()
            ->withoutEmbedding()
            ->with('dealer')
            ->whereIn('id', array_keys($scores))
            ->get()
            ->keyBy('id');

        $hits = [];
        foreach ($scores as $id => $score) {
            $listing = $listings->get($id);

            // Gone between the ranking query and this one.
            if ($listing !== null) {
                $hits[] = new ListingSearchHit($listing, $score);
            }
        }

        return $hits;
    }
}
