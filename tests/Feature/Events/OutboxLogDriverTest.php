<?php

use App\Shared\Events\EventBus;
use App\Shared\Events\LogEventBus;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/EventHelpers.php';
require_once __DIR__.'/../Shared/LogCapture.php';

it('publishes with the log driver and no broker, end to end', function () {
    expect(config('eventbus.driver'))->toBe('log')
        ->and(app(EventBus::class))->toBeInstanceOf(LogEventBus::class);
    $log = captureLog();
    $id = recordOutboxEvent(['lead_id' => 7, 'listing_id' => 8, 'dealer_id' => 9]);

    $this->artisan('outbox:relay', ['--once' => true])->assertSuccessful();

    $records = array_values(array_filter(capturedRecords($log), fn (array $r) => ($r['message'] ?? '') === 'Domain event published'));
    expect($records)->toHaveCount(1)
        ->and($records[0]['context']['event_id'] ?? null)->toBe($id)
        ->and(DB::table('outbox_events')->where('event_id', $id)->value('published_at'))->not->toBeNull()
        ->and((string) file_get_contents($log))->not->toContain('jane')->not->toContain('@');
});
