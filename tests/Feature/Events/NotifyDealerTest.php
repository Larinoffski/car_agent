<?php

use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Mail\LeadNotification;
use App\Modules\Leads\Models\Lead;
use App\Modules\Leads\Notification\NotifyDealer;
use App\Modules\Listings\Models\Dealer;
use App\Modules\Listings\Models\Listing;
use App\Shared\Events\EventBus;
use App\Shared\Events\EventEnvelope;
use App\Shared\Events\PoisonMessage;
use App\Shared\Outbox\OutboxRelay;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

require_once __DIR__.'/EventHelpers.php';
require_once __DIR__.'/../Shared/LogCapture.php';

/** @return array{0: Lead, 1: Dealer} */
function leadForDealer(): array
{
    $dealer = Dealer::factory()->create(['email' => 'sales@dealer.example']);
    $listing = Listing::factory()->create(['dealer_id' => $dealer->id, 'title' => '2021 Toyota Camry SE']);
    $lead = Lead::factory()->create(['listing_id' => $listing->id, 'contact_name' => 'Jane Buyer', 'email' => 'jane.buyer@buyer.example', 'phone' => '+1 403 555 0142', 'message' => 'Is a test drive possible on Friday?']);

    return [$lead, $dealer];
}

function leadCreatedEvent(Lead $lead, ?string $eventId = null, ?array $payload = null): EventEnvelope
{
    return new EventEnvelope($eventId ?? Str::uuid()->toString(), 'lead.created', $payload ?? ['lead_id' => $lead->id, 'listing_id' => $lead->listing_id, 'dealer_id' => 0]);
}

it('mails the dealer, marks the lead sent and records the event', function () {
    Mail::fake();
    [$lead, $dealer] = leadForDealer();
    $event = leadCreatedEvent($lead);

    app(NotifyDealer::class)->handle($event);

    Mail::assertSent(LeadNotification::class, 1);
    Mail::assertSent(LeadNotification::class, fn (LeadNotification $mail) => $mail->hasTo($dealer->email));
    expect($lead->fresh()?->status)->toBe(LeadStatus::Sent)
        ->and(DB::table('processed_events')->where(['consumer' => 'leads.notify_dealer', 'event_id' => $event->eventId])->count())->toBe(1);
});

it('puts the listing and the contact details read from the database into the mail', function () {
    [$lead] = leadForDealer();

    $mail = (new LeadNotification($lead, $lead->listing, $lead->listing->dealer))->render();

    expect($mail)->toContain('2021 Toyota Camry SE')->toContain('Jane Buyer')->toContain('jane.buyer@buyer.example')
        ->toContain('+1 403 555 0142')->toContain('Is a test drive possible on Friday?')->toContain('#'.$lead->id);
});

it('does nothing for the same event delivered again: one mail, one status change', function () {
    Mail::fake();
    [$lead] = leadForDealer();
    $event = leadCreatedEvent($lead);
    $handler = app(NotifyDealer::class);

    $handler->handle($event);
    $handler->handle($event);

    Mail::assertSent(LeadNotification::class, 1);
    expect(DB::table('processed_events')->count())->toBe(1);
});

it('sends no second mail for a second event of a lead that was already notified', function () {
    Mail::fake();
    [$lead] = leadForDealer();
    $handler = app(NotifyDealer::class);

    $handler->handle(leadCreatedEvent($lead));
    $handler->handle(leadCreatedEvent($lead));

    Mail::assertSent(LeadNotification::class, 1);
    expect(DB::table('processed_events')->count())->toBe(2);
});

it('leaves the lead new and the event unrecorded when the mail fails, and succeeds on the next delivery', function () {
    [$lead] = leadForDealer();
    $event = leadCreatedEvent($lead);
    // The transport fails: the array mailer dispatches MessageSending before it sends.
    Event::listen(MessageSending::class, fn () => throw new RuntimeException('connection refused'));

    expect(fn () => app(NotifyDealer::class)->handle($event))->toThrow(RuntimeException::class, 'connection refused');
    expect($lead->fresh()?->status)->toBe(LeadStatus::New)->and(DB::table('processed_events')->count())->toBe(0);

    Event::forget(MessageSending::class);
    app(NotifyDealer::class)->handle($event);

    expect($lead->fresh()?->status)->toBe(LeadStatus::Sent)
        ->and(DB::table('processed_events')->count())->toBe(1);
});

it('does not mail again when the lead is already sent but the event was not recorded', function () {
    Mail::fake();
    [$lead] = leadForDealer();
    $lead->forceFill(['status' => LeadStatus::Sent])->save();
    $event = leadCreatedEvent($lead);

    app(NotifyDealer::class)->handle($event);

    Mail::assertNothingSent();
    expect(DB::table('processed_events')->where('event_id', $event->eventId)->count())->toBe(1);
});

it('calls a message poison when it can never be processed', function (Closure $event) {
    Mail::fake();
    [$lead] = leadForDealer();

    expect(fn () => app(NotifyDealer::class)->handle($event($lead)))->toThrow(PoisonMessage::class);

    Mail::assertNothingSent();
    expect(DB::table('processed_events')->count())->toBe(0);
})->with([
    'a lead that does not exist' => [fn (Lead $lead) => leadCreatedEvent($lead, payload: ['lead_id' => $lead->id + 1000])],
    'no lead id' => [fn (Lead $lead) => leadCreatedEvent($lead, payload: ['listing_id' => 1])],
    'a lead id that is not an integer' => [fn (Lead $lead) => leadCreatedEvent($lead, payload: ['lead_id' => 'abc'])],
    'another event name' => [fn (Lead $lead) => new EventEnvelope(Str::uuid()->toString(), 'lead.deleted', ['lead_id' => $lead->id])],
]);

it('keeps contact details out of the log', function () {
    Mail::fake();
    $log = captureLog();
    [$lead] = leadForDealer();

    app(NotifyDealer::class)->handle(leadCreatedEvent($lead));

    expect((string) file_get_contents($log))->not->toContain('jane.buyer')->not->toContain('Jane Buyer')->not->toContain('555');
});

it('takes a lead from the outbox to the dealer: relay, then handler', function () {
    Mail::fake();
    [$lead] = leadForDealer();
    $eventId = recordOutboxEvent(['lead_id' => $lead->id, 'listing_id' => $lead->listing_id, 'dealer_id' => 0]);
    $bus = new RecordingEventBus;
    $this->app->instance(EventBus::class, $bus);

    app(OutboxRelay::class)->relay(10);
    // What the broker would hand to the consumer: the envelope of the bus.
    [$published] = $bus->published;
    app(NotifyDealer::class)->handle(new EventEnvelope($published['event_id'], $published['name'], $published['payload']));

    Mail::assertSent(LeadNotification::class, 1);
    expect($published['event_id'])->toBe($eventId)->and($lead->fresh()?->status)->toBe(LeadStatus::Sent);
});

it('does not mail the dealer about a lead that was closed before the event was consumed, and records the event as handled', function () {
    Mail::fake();
    $log = captureLog();
    [$lead] = leadForDealer();
    $lead->status = LeadStatus::Closed;
    $lead->save();
    $event = leadCreatedEvent($lead);

    app(NotifyDealer::class)->handle($event);

    Mail::assertNothingSent();
    $records = array_values(array_filter(capturedRecords($log), fn (array $r): bool => str_contains((string) $r['message'], 'closed')));
    expect($lead->fresh()?->status)->toBe(LeadStatus::Closed)
        ->and(DB::table('processed_events')->where(['consumer' => 'leads.notify_dealer', 'event_id' => $event->eventId])->count())->toBe(1)
        ->and($records)->toHaveCount(1)
        ->and(json_encode($records[0]))->toContain((string) $lead->id)->toContain($event->eventId)->not->toContain('jane.buyer');
});
