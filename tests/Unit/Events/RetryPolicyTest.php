<?php

use App\Shared\Events\RetryPolicy;

require_once __DIR__.'/AmqpHelpers.php';

it('counts a message that was never dead-lettered as the first delivery', function () {
    expect((new RetryPolicy(3, 'work'))->deliveryNumber(delivered('{}')))->toBe(1);
});

it('counts the rejections from the work queue recorded in x-death', function () {
    $message = delivered('{}', deaths: [
        ['queue' => 'work.retry', 'reason' => 'expired', 'count' => 2],
        ['queue' => 'work', 'reason' => 'rejected', 'count' => 2],
    ]);

    expect((new RetryPolicy(5, 'work'))->deliveryNumber($message))->toBe(3);
});

it('ignores deaths of other queues and other reasons', function () {
    $message = delivered('{}', deaths: [
        ['queue' => 'other', 'reason' => 'rejected', 'count' => 4],
        ['queue' => 'work', 'reason' => 'expired', 'count' => 4],
    ]);

    expect((new RetryPolicy(5, 'work'))->deliveryNumber($message))->toBe(1);
});

it('retries until the configured number of deliveries and then gives up', function () {
    $policy = new RetryPolicy(3, 'work');

    expect($policy->shouldRetry(1))->toBeTrue()
        ->and($policy->shouldRetry(2))->toBeTrue()
        ->and($policy->shouldRetry(3))->toBeFalse()
        ->and($policy->shouldRetry(4))->toBeFalse();
});

it('does not allow fewer than one delivery', function () {
    expect(fn () => new RetryPolicy(0, 'work'))->toThrow(InvalidArgumentException::class);
});
