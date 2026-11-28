<?php

namespace App\Modules\Listings\Models;

use App\Modules\Listings\Enums\BodyType;
use App\Modules\Listings\Enums\FuelType;
use App\Modules\Listings\Enums\ListingStatus;
use App\Modules\Listings\Enums\Transmission;
use Carbon\CarbonImmutable;
use Database\Factories\ListingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $dealer_id
 * @property string $make
 * @property string $model
 * @property int $year
 * @property int $mileage_km
 * @property int $price_cents Canadian cents; money is never a float.
 * @property BodyType $body_type
 * @property Transmission $transmission
 * @property FuelType $fuel_type
 * @property string $title
 * @property string $description
 * @property ListingStatus $status
 * @property string|null $embedding_model Model string of the embedder that produced the stored vector.
 * @property string|null $embedding_hash SHA-256 over the model string and the embedded text.
 * @property CarbonImmutable|null $embedded_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class Listing extends Model
{
    /** @use HasFactory<ListingFactory> */
    use HasFactory;

    protected $fillable = [
        'dealer_id', 'make', 'model', 'year', 'mileage_km', 'price_cents',
        'body_type', 'transmission', 'fuel_type', 'title', 'description', 'status',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'mileage_km' => 'integer',
            'price_cents' => 'integer',
            'body_type' => BodyType::class,
            'transmission' => Transmission::class,
            'fuel_type' => FuelType::class,
            'status' => ListingStatus::class,
            'embedded_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Dealer, $this> */
    public function dealer(): BelongsTo
    {
        return $this->belongsTo(Dealer::class);
    }

    protected static function newFactory(): ListingFactory
    {
        return ListingFactory::new();
    }
}
