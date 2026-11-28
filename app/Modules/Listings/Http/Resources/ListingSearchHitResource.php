<?php

namespace App\Modules\Listings\Http\Resources;

use App\Modules\Listings\Search\ListingSearchHit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A listing as GET /api/v1/listings shows it, plus the score of the match.
 *
 * @property ListingSearchHit $resource
 */
class ListingSearchHitResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            ...ListingResource::make($this->resource->listing)->toArray($request),
            'score' => $this->resource->score,
        ];
    }
}
