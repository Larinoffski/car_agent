<?php

use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Models\Lead;
use App\Modules\Listings\Models\Listing;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('stores a lead for a listing with a status enum', function () {
    $lead = Lead::factory()->create()->fresh();

    expect($lead->status)->toBe(LeadStatus::New)
        ->and($lead->listing)->toBeInstanceOf(Listing::class)
        ->and($lead->phone)->toBeNull()
        ->and(Lead::factory()->create(['status' => 'sent'])->fresh()?->status)->toBe(LeadStatus::Sent);
});

it('refuses a lead status the enum does not know', function () {
    DB::table('leads')->insert([
        'listing_id' => Listing::factory()->create()->id,
        'contact_name' => 'A',
        'email' => 'a@buyer.example',
        'status' => 'lost',
    ]);
})->throws(QueryException::class);
