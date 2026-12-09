<?php

namespace Database\Factories;

use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Knowledge\Models\DealerDocument;
use App\Modules\Listings\Models\Dealer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DealerDocument>
 */
class DealerDocumentFactory extends Factory
{
    protected $model = DealerDocument::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'dealer_id' => Dealer::factory(),
            'topic' => fake()->randomElement(DocumentTopic::cases()),
            'title' => fake()->sentence(3),
            'body' => fake()->paragraphs(3, true),
        ];
    }
}
