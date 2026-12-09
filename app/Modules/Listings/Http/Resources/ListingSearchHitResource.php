<?php

namespace App\Modules\Listings\Http\Resources;

use App\Modules\Listings\Search\ListingSearchHit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A listing as GET /api/v1/listings shows it, plus the score of the match and, for a search in another language than
 * English, the translation that matched (the listing's own title and description stay the English original).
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
            'translation' => $this->when($this->resource->translation !== null, fn (): array => [
                'language' => $this->resource->translation?->language,
                'title' => $this->resource->translation?->title,
                'description' => $this->resource->translation?->description,
            ]),
        ];
    }
}
