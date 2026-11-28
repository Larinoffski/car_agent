<?php

use App\Modules\Agent\Conversation\Models\Conversation;
use App\Modules\Agent\Conversation\Models\PendingAction;
use App\Modules\Agent\Conversation\PendingActionService;
use App\Modules\Agent\Conversation\PendingActionStatus;
use App\Modules\Leads\Models\Lead;
use App\Modules\Listings\Models\Listing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Like ConversationLockTest: two processes, committed rows, cleanup by hand.

// A killed run leaves committed rows behind, so the tables are emptied before a test as well as after it.
beforeEach(function () {
    $this->artisan('migrate')->assertSuccessful();
    DB::statement('TRUNCATE conversations, leads, listings, dealers RESTART IDENTITY CASCADE');
});

afterEach(function () {
    DB::statement('TRUNCATE conversations, leads, listings, dealers RESTART IDENTITY CASCADE');
});

it('creates exactly one lead when two confirmations of one action run at the same time', function () {
    $listing = Listing::factory()->create();
    $conversation = Conversation::query()->create(['public_id' => Str::uuid()->toString()]);
    $action = PendingAction::query()->create([
        'public_id' => Str::uuid()->toString(), 'conversation_id' => $conversation->id, 'type' => 'create_dealer_lead',
        'payload' => ['listing_id' => $listing->id, 'contact_name' => 'Jane Buyer', 'email' => 'jane@buyer.example', 'phone' => null, 'message' => null],
        'summary' => 's', 'status' => PendingActionStatus::Pending, 'expires_at' => now()->addMinutes(10),
    ]);
    $entered = tempnam(sys_get_temp_dir(), 'confirm');
    unlink($entered);

    DB::disconnect();
    $pid = pcntl_fork();
    if ($pid === 0) {
        try {
            // The first confirmation stops inside the creation of the lead, with the lock held.
            Lead::creating(function () use ($entered) {
                file_put_contents($entered, 'creating');
                usleep(1_500_000);
            });
            app(PendingActionService::class)->confirm($conversation->public_id, $action->public_id);
        } finally {
            posix_kill(posix_getpid(), SIGKILL);
        }
    }

    for ($i = 0; $i < 200 && ! file_exists($entered); $i++) {
        usleep(50_000);
    }
    expect(file_exists($entered))->toBeTrue('the first confirmation never reached the creation of the lead');

    $started = microtime(true);
    $second = app(PendingActionService::class)->confirm($conversation->public_id, $action->public_id);
    $waited = microtime(true) - $started;
    pcntl_waitpid($pid, $status);
    @unlink($entered);

    expect($waited)->toBeGreaterThan(0.5)
        ->and(Lead::query()->count())->toBe(1)
        ->and($second->status)->toBe(PendingActionStatus::Confirmed)
        ->and($second->lead_id)->toBe(Lead::query()->firstOrFail()->id);
});
