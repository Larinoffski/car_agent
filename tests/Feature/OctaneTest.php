<?php

use Laravel\Octane\Octane;

it('has Octane installed', function () {
    expect(class_exists(Octane::class))->toBeTrue();
});

it('serves Octane through FrankenPHP', function () {
    expect(config('octane.server'))->toBe('frankenphp');
});
