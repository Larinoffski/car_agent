<?php

namespace Database\Factories;

use App\Modules\Listings\Enums\BodyType;
use App\Modules\Listings\Enums\FuelType;
use App\Modules\Listings\Enums\ListingStatus;
use App\Modules\Listings\Enums\Transmission;
use App\Modules\Listings\Models\Dealer;
use App\Modules\Listings\Models\Listing;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Listing>
 */
class ListingFactory extends Factory
{
    protected $model = Listing::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $makes = ['Toyota', 'Honda', 'Ford', 'Mazda', 'Subaru'];
        $models = ['Alpha', 'Beta', 'Gamma', 'Delta'];
        $make = $makes[array_rand($makes)];
        $model = $models[array_rand($models)];
        $year = fake()->numberBetween(2010, 2025);

        return [
            'dealer_id' => Dealer::factory(),
            'make' => $make,
            'model' => $model,
            'year' => $year,
            'mileage_km' => fake()->numberBetween(0, 250000),
            'price_cents' => fake()->numberBetween(300000, 9000000),
            'body_type' => fake()->randomElement(BodyType::cases()),
            'transmission' => fake()->randomElement(Transmission::cases()),
            'fuel_type' => fake()->randomElement(FuelType::cases()),
            'title' => "$year $make $model",
            'description' => fake()->paragraph(),
            'status' => ListingStatus::Active,
        ];
    }

    public function sold(): static
    {
        return $this->state(['status' => ListingStatus::Sold]);
    }
}
