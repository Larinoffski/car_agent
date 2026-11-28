<?php

namespace App\Modules\Agent\Conversation\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
