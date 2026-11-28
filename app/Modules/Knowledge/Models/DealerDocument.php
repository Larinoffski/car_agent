<?php

namespace App\Modules\Knowledge\Models;

use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Listings\Models\Dealer;
use Carbon\CarbonImmutable;
use Database\Factories\DealerDocumentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $dealer_id
 * @property DocumentTopic $topic
 * @property string $title
 * @property string $body Plain text or simple Markdown; the offsets of the chunks point into it.
 * @property string|null $content_hash SHA-256 of the body the current chunks were cut from; null until indexed.
 * @property string|null $chunked_with "size:overlap" the chunker ran with for the current chunks; null until indexed.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class DealerDocument extends Model
{
    /** @use HasFactory<DealerDocumentFactory> */
    use HasFactory;

    protected $fillable = ['dealer_id', 'topic', 'title', 'body'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'topic' => DocumentTopic::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Every column but the body, which is the bulk of the row and which a read path that only names the document
     * does not show.
     *
     * @param  Builder<DealerDocument>  $query
     */
    public function scopeWithoutBody(Builder $query): void
    {
        $query->select(['id', 'dealer_id', 'topic', 'title', 'content_hash', 'chunked_with', 'created_at', 'updated_at']);
    }

    /** @return BelongsTo<Dealer, $this> */
    public function dealer(): BelongsTo
    {
        return $this->belongsTo(Dealer::class);
    }

    /** @return HasMany<DocumentChunk, $this> */
    public function chunks(): HasMany
    {
        return $this->hasMany(DocumentChunk::class, 'document_id');
    }

    protected static function newFactory(): DealerDocumentFactory
    {
        return DealerDocumentFactory::new();
    }
}
