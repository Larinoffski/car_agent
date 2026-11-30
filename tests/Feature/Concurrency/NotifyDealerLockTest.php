<?php

use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Models\Lead;
use App\Modules\Leads\Notification\NotifyDealer;
use App\Modules\Listings\Models\Dealer;
use App\Modules\Listings\Models\Listing;
use App\Shared\Events\EventEnvelope;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

// Like ConfirmLockTest: two processes, committed rows, cleanup by hand.

beforeEach(function () {
    $this->artisan('migrate')->assertSuccessful();
    DB::statement('TRUNCATE processed_events, leads, listings, dealers RESTART IDENTITY CASCADE');
});

afterEach(function () {
    DB::statement('TRUNCATE processed_events, leads, listings, dealers RESTART IDENTITY CASCADE');
});

it('sends one mail when two consumers get the same event at the same time', function () {
    $dealer = Dealer::factory()->create();
    $lead = Lead::factory()->create(['listing_id' => Listing::factory()->create(['dealer_id' => $dealer->id])->id]);
    $event = new EventEnvelope('11111111-1111-4111-8111-111111111111', 'lead.created', ['lead_id' => $lead->id]);
    $entered = tempnam(sys_get_temp_dir(), 'notify');
    unlink($entered);

    DB::disconnect();
    $pid = pcntl_fork();
    if ($pid === 0) {
        try {
            // The first consumer stops inside the sending of the mail, with the lead locked and nothing committed.
            Event::listen(MessageSending::class, function () use ($entered) {
                file_put_contents($entered, 'sending');
                usleep(1_500_000);
            });
            app(NotifyDealer::class)->handle($event);
        } finally {
            posix_kill(posix_getpid(), SIGKILL);
        }
    }

    for ($i = 0; $i < 200 && ! file_exists($entered); $i++) {
        usleep(50_000);
    }
    expect(file_exists($entered))->toBeTrue('the first consumer never reached the sending of the mail');

    $mailsOfSecond = 0;
    Event::listen(MessageSending::class, function () use (&$mailsOfSecond) {
        $mailsOfSecond++;
    });
    $started = microtime(true);
    app(NotifyDealer::class)->handle($event);
    $waited = microtime(true) - $started;
    pcntl_waitpid($pid, $status);
    @unlink($entered);

    expect($waited)->toBeGreaterThan(0.5)
        ->and($mailsOfSecond)->toBe(0)
        ->and(Lead::query()->findOrFail($lead->id)->status)->toBe(LeadStatus::Sent)
        ->and(DB::table('processed_events')->count())->toBe(1);
});
