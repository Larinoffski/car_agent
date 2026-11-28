<?php

namespace App\Modules\Listings\Http\Resources;

use App\Modules\Listings\Models\Listing;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The dealer is embedded only when the query loaded it, so a forgotten `with('dealer')`
 * shows up as a missing field in the contract test instead of as one query per row.
 *
 * @property Listing $resource
 */
class ListingResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $listing = $this->resource;

        return [
            'id' => $listing->id,
            'dealer' => DealerResource::make($this->whenLoaded('dealer')),
            'make' => $listing->make,
            'model' => $listing->model,
            'year' => $listing->year,
            'mileage_km' => $listing->mileage_km,
            'price_cents' => $listing->price_cents,
            'body_type' => $listing->body_type,
            'transmission' => $listing->transmission,
            'fuel_type' => $listing->fuel_type,
            'title' => $listing->title,
            'description' => $listing->description,
            'status' => $listing->status,
            'created_at' => $listing->created_at,
            'updated_at' => $listing->updated_at,
        ];
    }
}
