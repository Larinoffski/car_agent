<?php

use App\Modules\Leads\Models\Lead;
use App\Modules\Leads\Notification\NotifyDealer;
use App\Modules\Listings\Models\Dealer;
use App\Modules\Listings\Models\Listing;
use App\Shared\Events\EventEnvelope;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

// `leads:notify-dealer` lives for days: the log Context of one message must not reach the next one (ADR 0073).

function leadCreatedForContextTest(): EventEnvelope
{
    $dealer = Dealer::factory()->create();
    $listing = Listing::factory()->create(['dealer_id' => $dealer->id]);
    $lead = Lead::factory()->create(['listing_id' => $listing->id]);

    return new EventEnvelope(Str::uuid()->toString(), 'lead.created', ['lead_id' => $lead->id, 'listing_id' => $lead->listing_id, 'dealer_id' => 0]);
}

it('starts each message of the consumer with an empty log context', function () {
    Mail::fake();
    $handler = app(NotifyDealer::class);

    Context::add('conversation_id', 'left-by-the-first-message');
    $handler->handle(leadCreatedForContextTest());
    expect(Context::has('conversation_id'))->toBeFalse();

    Context::add('conversation_id', 'left-by-the-second-message');
    $handler->handle(leadCreatedForContextTest());
    expect(Context::has('conversation_id'))->toBeFalse();
});
