<?php

namespace App\Modules\Leads\Models;

use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Listings\Models\Listing;
use Database\Factories\LeadFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $listing_id
 * @property string $contact_name
 * @property string $email
 * @property string|null $phone
 * @property string|null $message
 * @property LeadStatus $status
 */
class Lead extends Model
{
    /** @use HasFactory<LeadFactory> */
    use HasFactory;

    protected $fillable = ['listing_id', 'contact_name', 'email', 'phone', 'message', 'status'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => LeadStatus::class];
    }

    /** @return BelongsTo<Listing, $this> */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

    protected static function newFactory(): LeadFactory
    {
        return LeadFactory::new();
    }
}
