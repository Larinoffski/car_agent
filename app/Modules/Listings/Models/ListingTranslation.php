<?php

namespace App\Modules\Listings\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The title and description of a listing in one target language (ADR 0061), written by the translate job.
 *
 * @property int $id
 * @property int $listing_id
 * @property string $language Code of an App\Shared\Translation\Language other than the source.
 * @property string $title
 * @property string $description
 * @property string $source_hash SHA-256 over the translator model and the English text this was translated from.
 * @property string $translator_model
 * @property string|null $embedding_model
 * @property string|null $embedding_hash SHA-256 over the embedder model and the text that was embedded.
 * @property CarbonImmutable|null $embedded_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class ListingTranslation extends Model
{
    /** Every column but `embedding` and `search_vector`, as on Listing. */
    private const array COLUMNS_WITHOUT_EMBEDDING = [
        'id', 'listing_id', 'language', 'title', 'description', 'source_hash', 'translator_model',
        'embedding_model', 'embedding_hash', 'embedded_at', 'created_at', 'updated_at',
    ];

    protected $fillable = ['listing_id', 'language', 'title', 'description', 'source_hash', 'translator_model'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'embedded_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @param  Builder<ListingTranslation>  $query
     */
    public function scopeWithoutEmbedding(Builder $query): void
    {
        $query->select(self::COLUMNS_WITHOUT_EMBEDDING);
    }

    /** @return BelongsTo<Listing, $this> */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }
}
