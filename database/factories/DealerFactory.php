<?php

namespace Database\Factories;

use App\Modules\Listings\Models\Dealer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Dealer>
 */
class DealerFactory extends Factory
{
    protected $model = Dealer::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => fake()->company().' Motors',
            'city' => fake()->city(),
            'province' => fake()->randomElement(['AB', 'BC', 'MB', 'NB', 'NL', 'NS', 'ON', 'PE', 'QC', 'SK']),
            'phone' => '+1 416 555 '.fake()->numerify('01##'),
            'email' => fake()->unique()->userName().'@dealer.example',
        ];
    }
}
