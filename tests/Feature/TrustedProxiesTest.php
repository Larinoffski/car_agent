<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::get('/_probe', fn (Request $request) => [
        'ip' => $request->ip(),
        'secure' => $request->isSecure(),
        'host' => $request->getHost(),
        'port' => $request->getPort(),
        'base' => $request->getBaseUrl(),
    ]);
});

it('takes the client address and scheme from a proxy inside the compose network', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.5'])
        ->withHeaders(['X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Proto' => 'https'])
        ->getJson('/_probe')
        ->assertOk()
        ->assertJson(['ip' => '203.0.113.7', 'secure' => true]);
});

it('ignores forwarded headers from a peer outside the private ranges', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
        ->withHeaders(['X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Proto' => 'https'])
        ->getJson('/_probe')
        ->assertOk()
        ->assertJson(['ip' => '198.51.100.9', 'secure' => false]);
});

it('ignores forwarded host, port and prefix even from a trusted proxy', function () {
    $server = ['REMOTE_ADDR' => '172.18.0.5'];
    $plain = $this->withServerVariables($server)->getJson('/_probe')->json();

    $this->withServerVariables($server)
        ->withHeaders([
            'X-Forwarded-Host' => 'evil.example',
            'X-Forwarded-Port' => '4443',
            'X-Forwarded-Prefix' => '/evil',
        ])
        ->getJson('/_probe')
        ->assertOk()
        ->assertJson(['host' => $plain['host'], 'port' => $plain['port'], 'base' => $plain['base']]);
});
