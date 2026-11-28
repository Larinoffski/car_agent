<?php

namespace Database\Factories;

use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Models\Lead;
use App\Modules\Listings\Models\Listing;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Lead>
 */
class LeadFactory extends Factory
{
    protected $model = Lead::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'listing_id' => Listing::factory(),
            'contact_name' => fake()->name(),
            'email' => fake()->unique()->userName().'@buyer.example',
            'phone' => null,
            'message' => null,
            'status' => LeadStatus::New,
        ];
    }
}
