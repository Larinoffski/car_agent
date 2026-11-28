<?php

namespace App\Modules\Knowledge\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A passage of a dealer document that is embedded and searched on its own (ADR 0048).
 *
 * @property int $id
 * @property int $document_id
 * @property int $position Index of the chunk within its document, from 0.
 * @property string $content
 * @property int $start_offset Character offset into the document body, from 0.
 * @property int $end_offset Character offset into the document body, exclusive.
 * @property string|null $embedding_model
 * @property string|null $embedding_hash SHA-256 over the model string and the content.
 * @property CarbonImmutable|null $embedded_at
 */
class DocumentChunk extends Model
{
    public $timestamps = false;

    /** Every column but `embedding` and `search_vector`: no read path shows either. */
    private const array COLUMNS_WITHOUT_EMBEDDING = [
        'id', 'document_id', 'position', 'content', 'start_offset', 'end_offset', 'embedding_model', 'embedding_hash', 'embedded_at',
    ];

    protected $fillable = ['document_id', 'position', 'content', 'start_offset', 'end_offset'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'start_offset' => 'integer',
            'end_offset' => 'integer',
            'embedded_at' => 'immutable_datetime',
        ];
    }

    /**
     * @param  Builder<DocumentChunk>  $query
     */
    public function scopeWithoutEmbedding(Builder $query): void
    {
        $query->select(self::COLUMNS_WITHOUT_EMBEDDING);
    }

    /** @return BelongsTo<DealerDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(DealerDocument::class, 'document_id');
    }
}
