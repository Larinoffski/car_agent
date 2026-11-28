<?php

namespace App\Modules\Listings\Http\Resources;

use App\Modules\Listings\Models\Dealer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Dealer $resource
 */
class DealerResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            'city' => $this->resource->city,
            'province' => $this->resource->province,
        ];
    }
}
