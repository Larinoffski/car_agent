<?php

namespace App\Modules\Agent\Conversation\Models;

use App\Modules\Agent\Conversation\ConversationNotFound;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;

/**
 * A conversation with the agent. `public_id` is its only credential in the MVP (ADR 0057); `id` never leaves the
 * application.
 *
 * @property int $id
 * @property string $public_id
 * @property string|null $busy_token
 * @property CarbonImmutable|null $busy_until
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class Conversation extends Model
{
    protected $fillable = ['public_id', 'busy_token', 'busy_until'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['busy_until' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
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

        $conversation = self::query()->where('public_id', $publicId)->lockForUpdate()->first() ?? throw new ConversationNotFound;

        return $conversation->markLogContext();
    }

    /** Finds the conversation by its public id, without a lock; for reads. */
    public static function byPublicId(string $publicId): self
    {
        $conversation = (Str::isUuid($publicId) ? self::query()->where('public_id', $publicId)->first() : null) ?? throw new ConversationNotFound;

        return $conversation->markLogContext();
    }

    /**
     * The value that stands for a conversation in logs and queued job payloads: the first 16 hex characters of the
     * SHA-256 of its public id (ADR 0073). The public id is the conversation's only credential (ADR 0057), so it never
     * enters a log; support derives this value from a public id to search the logs.
     */
    public static function logId(string $publicId): string
    {
        return substr(hash('sha256', $publicId), 0, 16);
    }

    /**
     * Puts the log correlation value of the conversation in the log context: every log record of the rest of the
     * request or run carries it as `conversation_id` (ADR 0073). The Context facade is scoped, so Octane drops it
     * after the request.
     */
    public function markLogContext(): self
    {
        Context::add('conversation_id', self::logId($this->public_id));

        return $this;
    }

    /** The position the next message of the conversation takes. */
    public function nextMessagePosition(): int
    {
        return $this->lastPosition($this->messages()) + 1;
    }

    /** The highest position among the stored tool calls; 0 for none. */
    public function lastToolCallPosition(): int
    {
        return $this->lastPosition($this->toolCalls());
    }

    /** @param  HasMany<ConversationMessage, $this>|HasMany<ConversationToolCall, $this>  $rows */
    private function lastPosition(HasMany $rows): int
    {
        $last = $rows->max('position');

        return is_numeric($last) ? (int) $last : 0;
    }

    /** A turn is running: the mark is set and has not expired. */
    public function isBusy(): bool
    {
        return $this->busy_token !== null && $this->busy_until !== null && $this->busy_until->isFuture();
    }

    /**
     * Marks the conversation busy and returns the token that only the caller knows. Call it inside the transaction
     * that locked the row and found it free.
     */
    public function markBusy(): string
    {
        $token = Str::random(40);
        $this->forceFill(['busy_token' => $token, 'busy_until' => now()->addSeconds(config()->integer('agent.chat.busy_ceiling_seconds'))])->save();

        return $token;
    }

    /** Clears the mark if it is still the one with this token; a mark that someone else took over stays. */
    public static function release(int $id, string $token): void
    {
        self::query()->whereKey($id)->where('busy_token', $token)->update(['busy_token' => null, 'busy_until' => null]);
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
