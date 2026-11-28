<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::get('/_probe', fn (Request $request) => [
        'ip' => $request->ip(),
        'secure' => $request->isSecure(),
    ]);
});

it('takes the client address and scheme from a proxy inside the compose network', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.5'])
        ->withHeaders(['X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Proto' => 'https'])
        ->getJson('/_probe')
        ->assertOk()
        ->assertExactJson(['ip' => '203.0.113.7', 'secure' => true]);
});

it('ignores forwarded headers from a peer outside the private ranges', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
        ->withHeaders(['X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Proto' => 'https'])
        ->getJson('/_probe')
        ->assertOk()
        ->assertExactJson(['ip' => '198.51.100.9', 'secure' => false]);
});
