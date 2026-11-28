<?php

namespace App\Modules\Agent\Conversation\Models;

use App\Modules\Agent\Conversation\ConversationNotFound;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A conversation with the agent. `public_id` is its only credential in the MVP (ADR 0057); `id` never leaves the
 * application.
 *
 * @property int $id
 * @property string $public_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class Conversation extends Model
{
    protected $fillable = ['public_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /**
     * Finds the conversation by its public id and locks its row until the transaction ends: whatever else changes the
     * conversation (a turn, a confirmation) waits for it. Call it inside a transaction.
     *
     * @throws ConversationNotFound When the id is not a UUID or names no conversation.
     */
    public static function lockedByPublicId(string $publicId): self
    {
        if (! Str::isUuid($publicId)) {
            throw new ConversationNotFound;
        }

        return self::query()->where('public_id', $publicId)->lockForUpdate()->first() ?? throw new ConversationNotFound;
    }

    /** Finds the conversation by its public id, without a lock; for reads. */
    public static function byPublicId(string $publicId): self
    {
        return (Str::isUuid($publicId) ? self::query()->where('public_id', $publicId)->first() : null) ?? throw new ConversationNotFound;
    }

    /** The position the next message of the conversation takes. */
    public function nextMessagePosition(): int
    {
        return $this->messages()->count() + 1;
    }

    /** @return HasMany<ConversationTurn, $this> */
    public function turns(): HasMany
    {
        return $this->hasMany(ConversationTurn::class)->orderBy('position');
    }

    /** @return HasMany<ConversationMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(ConversationMessage::class)->orderBy('position');
    }

    /** @return HasMany<ConversationToolCall, $this> */
    public function toolCalls(): HasMany
    {
        return $this->hasMany(ConversationToolCall::class)->orderBy('position');
    }
}
