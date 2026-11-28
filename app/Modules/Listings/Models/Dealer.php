<?php

namespace App\Modules\Listings\Models;

use Database\Factories\DealerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string $city
 * @property string $province Two-letter Canadian province or territory code.
 * @property string $phone
 * @property string $email
 */
class Dealer extends Model
{
    /** @use HasFactory<DealerFactory> */
    use HasFactory;

    protected $fillable = ['name', 'city', 'province', 'phone', 'email'];

    /** @return HasMany<Listing, $this> */
    public function listings(): HasMany
    {
        return $this->hasMany(Listing::class);
    }

    protected static function newFactory(): DealerFactory
    {
        return DealerFactory::new();
    }
}
