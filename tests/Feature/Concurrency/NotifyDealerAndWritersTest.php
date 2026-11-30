<?php

use App\Modules\Leads\Actions\MarkListingSold;
use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Models\Lead;
use App\Modules\Leads\Notification\NotifyDealer;
use App\Modules\Listings\Models\Dealer;
use App\Modules\Listings\Models\Listing;
use App\Shared\Events\EventEnvelope;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

// A writer of several leads and NotifyDealer on the same lead: whoever locks the lead first decides, nobody deadlocks, and a
// lead is never both sent and closed. Each case pauses the first process while it holds the lead, starts the second, waits until
// the second is blocked on the lock, and only then lets the first go: no sleep decides the order.

require_once __DIR__.'/ConcurrencyHelpers.php';

beforeEach(function () {
    reapChildren();
    $this->artisan('migrate')->assertSuccessful();
    DB::statement('TRUNCATE processed_events, leads, listings, dealers RESTART IDENTITY CASCADE');
});

afterEach(function () {
    reapChildren();
    DB::statement('TRUNCATE processed_events, leads, listings, dealers RESTART IDENTITY CASCADE');
});

/** @return array{0: Listing, 1: Lead, 2: EventEnvelope} */
function leadToNotify(): array
{
    $listing = Listing::factory()->create(['dealer_id' => Dealer::factory()->create()->id]);
    $lead = Lead::factory()->create(['listing_id' => $listing->id]);

    return [$listing, $lead, new EventEnvelope('22222222-2222-4222-8222-222222222222', 'lead.created', ['lead_id' => $lead->id])];
}

/** The work of a notifying child: it reports how many mails it sent. */
function notifyAndCountMails(EventEnvelope $event): Closure
{
    return function () use ($event): int {
        $mails = 0;
        Event::listen(MessageSending::class, function () use (&$mails) {
            $mails++;
        });
        app(NotifyDealer::class)->handle($event);

        return $mails;
    };
}

it('lets NotifyDealer win when it locks the lead first: the lead stays sent, the writer closes nothing', function () {
    [$listing, $lead, $event] = leadToNotify();
    $sending = signalPath();
    $release = signalPath();

    $notify = forkChild(function () use ($event, $sending, $release): int {
        $mails = 0;
        Event::listen(MessageSending::class, function () use (&$mails, $sending, $release) {
            $mails++;
            sendSignal($sending); // the lead is locked and the mail is being sent
            waitForSignal($release);
        });
        app(NotifyDealer::class)->handle($event);

        return $mails;
    });
    expect(waitForSignal($sending))->toBeTrue('NotifyDealer never reached the sending of the mail');
    $writer = forkChild(fn () => app(MarkListingSold::class)->handle($listing->id));
    expect(waitForLockWaiters())->toBeTrue('the writer did not wait for the lead');
    sendSignal($release);

    expect(childResult($notify))->toBe('ok:1')->and(childResult($writer))->toBe('ok:0');
    expect($lead->fresh()?->status)->toBe(LeadStatus::Sent)
        ->and($listing->fresh()?->status->value)->toBe('sold')
        ->and(DB::table('processed_events')->count())->toBe(1);
    @unlink($sending);
    @unlink($release);
});

it('lets the writer win when it locks the lead first: the lead is closed and NotifyDealer sends nothing but records the event', function () {
    [$listing, $lead, $event] = leadToNotify();
    $locked = signalPath();
    $release = signalPath();

    $writer = forkChild(function () use ($listing, $locked, $release): int {
        // Pause the writer right after the statement that locked the leads, before it closes them.
        DB::listen(function (QueryExecuted $query) use ($locked, $release) {
            if (str_contains($query->sql, 'from "leads"') && str_contains($query->sql, 'for update')) {
                sendSignal($locked);
                waitForSignal($release);
            }
        });

        return app(MarkListingSold::class)->handle($listing->id);
    });
    expect(waitForSignal($locked))->toBeTrue('the writer never locked the leads');
    $notify = forkChild(notifyAndCountMails($event));
    expect(waitForLockWaiters())->toBeTrue('NotifyDealer did not wait for the lead');
    sendSignal($release);

    expect(childResult($writer))->toBe('ok:1')->and(childResult($notify))->toBe('ok:0');
    expect($lead->fresh()?->status)->toBe(LeadStatus::Closed)
        ->and(DB::table('processed_events')->count())->toBe(1);
    @unlink($locked);
    @unlink($release);
});
