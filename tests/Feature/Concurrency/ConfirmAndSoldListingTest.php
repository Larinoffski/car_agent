<?php

use App\Modules\Agent\Conversation\Models\Conversation;
use App\Modules\Agent\Conversation\Models\PendingAction;
use App\Modules\Agent\Conversation\PendingActionService;
use App\Modules\Agent\Conversation\PendingActionStatus;
use App\Modules\Listings\Models\Listing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Position 2 of the lock order (ADR 0071): confirming a request takes the listing row before it reads whether the listing is
// still active, so it cannot create a lead for a listing that listings:mark-sold is marking sold at that moment.

require_once __DIR__.'/ConcurrencyHelpers.php';

beforeEach(function () {
    reapChildren();
    $this->artisan('migrate')->assertSuccessful();
    DB::statement('TRUNCATE conversations, leads, listings, dealers RESTART IDENTITY CASCADE');
});

afterEach(function () {
    reapChildren();
    releaseHolder();
    DB::statement('TRUNCATE conversations, leads, listings, dealers RESTART IDENTITY CASCADE');
});

it('makes a confirmation wait for a listing that is being marked sold, and then refuse it: no lead for a sold listing', function () {
    $listing = Listing::factory()->create();
    $conversation = Conversation::query()->create(['public_id' => Str::uuid()->toString()]);
    $action = PendingAction::query()->create([
        'public_id' => Str::uuid()->toString(), 'conversation_id' => $conversation->id, 'type' => 'create_dealer_lead',
        'payload' => ['listing_id' => $listing->id, 'contact_name' => 'Jane Buyer', 'email' => 'jane@buyer.example', 'phone' => null, 'message' => null],
        'summary' => 's', 'status' => PendingActionStatus::Pending, 'expires_at' => now()->addMinutes(10),
    ]);

    // The writer: holds the listing for update, as listings:mark-sold does between locking it and committing.
    $holder = holderConnection();
    $holder->beginTransaction();
    $holder->select('SELECT id FROM listings WHERE id = ? FOR UPDATE', [$listing->id]);

    $confirm = forkChild(function () use ($conversation, $action) {
        app(PendingActionService::class)->confirm($conversation->public_id, $action->public_id);

        return 'confirmed';
    });
    expect(waitForLockWaiters())->toBeTrue('the confirmation did not wait for the listing row');
    $holder->update("UPDATE listings SET status = 'sold' WHERE id = ?", [$listing->id]);
    $holder->commit();

    $result = childResult($confirm);
    expect($result)->toContain('ActionRejected')
        ->and(DB::table('leads')->count())->toBe(0)
        ->and(PendingAction::query()->findOrFail($action->id)->status)->toBe(PendingActionStatus::Failed);
});
