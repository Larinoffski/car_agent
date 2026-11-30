<?php

use App\Modules\Agent\Conversation\Models\Conversation;
use App\Shared\Llm\FakeLlmClient;
use App\Shared\Logging\StructuredLogFormatter;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;

require_once __DIR__.'/../Agent/Helpers.php';
require_once __DIR__.'/../Agent/ConversationHelpers.php';

// The JSON log format of the stderr channel (ADR 0073): one object per line, correlation fields at the top level.

/** @return non-empty-string The file that gets every record, written with the formatter the stderr channel uses in json mode. */
function structuredLog(): string
{
    $path = tempnam(sys_get_temp_dir(), 'slog');
    config([
        'logging.default' => 'structured',
        'logging.channels.structured' => ['driver' => 'single', 'path' => $path, 'level' => 'debug', 'formatter' => StructuredLogFormatter::class, 'replace_placeholders' => true],
    ]);
    Log::forgetChannel('structured');

    return $path;
}

/** @return list<array<string, mixed>> */
function structuredRecords(string $path): array
{
    $lines = array_values(array_filter(explode("\n", (string) file_get_contents($path))));

    return array_map(static function (string $line): array {
        $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        expect($record)->toBeArray();

        return $record;
    }, $lines);
}

it('writes one JSON object per line with timestamp, level, message and environment', function () {
    $path = structuredLog();

    Log::warning('Something {what} happened.', ['what' => 'odd', 'count' => 3]);

    $records = structuredRecords($path);
    expect($records)->toHaveCount(1)
        ->and($records[0]['message'])->toBe('Something odd happened.')
        ->and($records[0]['level'])->toBe('warning')
        ->and($records[0]['environment'])->toBe('testing')
        ->and(strtotime((string) $records[0]['timestamp']))->not->toBeFalse()
        ->and($records[0]['context']['count'])->toBe(3)
        ->and($records[0])->not->toHaveKey('request_id')->not->toHaveKey('conversation_id');
});

it('writes an exception as class, class-only message and trace in fields, on one line', function () {
    $path = structuredLog();

    Log::error('It failed.', ['exception' => new RuntimeException("first line\nsecond line")]);

    expect(substr_count((string) file_get_contents($path), "\n"))->toBe(1);
    $exception = structuredRecords($path)[0]['exception'];
    expect($exception['class'])->toBe(RuntimeException::class)
        ->and($exception['message'])->toBe('RuntimeException')
        ->and($exception['trace'])->toBeArray()->not->toBeEmpty();
});

it('puts the request id and the conversation id of the context at the top level', function () {
    $path = structuredLog();
    Context::add('request_id', 'req-1');
    Context::add('conversation_id', '9d4c6c1e-3c44-4a53-a3a6-9e2f1d2f3a11');

    Log::info('inside');

    $record = structuredRecords($path)[0];
    expect($record['request_id'])->toBe('req-1')->and($record['conversation_id'])->toBe('9d4c6c1e-3c44-4a53-a3a6-9e2f1d2f3a11');
});

it('stamps every record of a chat request with the request id and the conversation id, and none holds contact details', function () {
    $path = structuredLog();
    app(FakeLlmClient::class)->push(scriptedFinal('Hello.'));
    app(FakeLlmClient::class)->push(new RuntimeException('Client error: {"text":"jane.buyer@buyer.example +1 403 555 0142"}'));

    $first = $this->postJson('/api/v1/chat', ['message' => 'Hi'], ['X-Request-Id' => 'chat-1'])->assertOk();
    $id = $first->json('conversation_id');
    $this->postJson('/api/v1/chat', ['message' => 'I am Jane Buyer, jane.buyer@buyer.example, +1 403 555 0142', 'conversation_id' => $id], ['X-Request-Id' => 'chat-2'])->assertOk();
    $this->getJson("/api/v1/chat/{$id}", ['X-Request-Id' => 'chat-3'])->assertOk();

    $records = structuredRecords($path);
    $second = array_values(array_filter($records, static fn (array $r): bool => ($r['request_id'] ?? null) === 'chat-2'));
    expect($second)->not->toBeEmpty();
    foreach ($second as $record) {
        expect($record['conversation_id'])->toBe(substr(hash('sha256', $id), 0, 16));
    }
    expect($records)->not->toBeEmpty();
    $raw = (string) file_get_contents($path);
    expect($raw)->not->toContain('jane.buyer')->not->toContain('Jane Buyer')->not->toContain('555');
});

it('never lets the conversation public id into a log line or a queued job payload', function () {
    $path = structuredLog();
    app(FakeLlmClient::class)->push(scriptedFinal('Hello.'));
    $id = $this->postJson('/api/v1/chat', ['message' => 'Hi'])->assertOk()->json('conversation_id');
    $this->getJson("/api/v1/chat/{$id}")->assertOk();

    expect((string) file_get_contents($path))->not->toContain($id)->toContain(substr(hash('sha256', $id), 0, 16));
    // What a dispatched job would carry (`Context::dehydrate()` feeds the queue payload and so `failed_jobs`).
    expect(json_encode(Context::dehydrate()))->not->toContain($id)->toContain(substr(hash('sha256', $id), 0, 16));
});

it('carries no conversation id in a record written outside a request', function () {
    $path = structuredLog();

    Log::info('A job ran.');

    expect(structuredRecords($path)[0])->not->toHaveKey('request_id')->not->toHaveKey('conversation_id');
});

it('does not leak the conversation id of one request into the next one of the same process', function () {
    $path = structuredLog();
    $conversation = Conversation::query()->create(['public_id' => (string) Str::uuid()]);
    $this->getJson("/api/v1/chat/{$conversation->public_id}")->assertOk();
    // What Octane does between two requests.
    app()->forgetScopedInstances();
    Log::info('after');

    $records = array_values(array_filter(structuredRecords($path), static fn (array $r): bool => $r['message'] === 'after'));
    expect($records[0])->not->toHaveKey('conversation_id');
});

it('selects the stderr formatter with LOG_FORMAT', function (string $format, ?string $expected) {
    Env::getRepository()->set('LOG_FORMAT', $format);
    try {
        $config = require config_path('logging.php');
    } finally {
        Env::getRepository()->clear('LOG_FORMAT');
    }

    expect($config['channels']['stderr']['formatter'])->toBe($expected);
})->with([
    'json' => ['json', StructuredLogFormatter::class],
    'line' => ['line', null],
]);

/**
 * Evaluates config/logging.php with the given variables (null removes one) in every place Env reads from; the
 * repository itself is immutable for a variable that the process already has (APP_ENV), so it is not used to set them.
 *
 * @param  array<string, string|null>  $env
 */
function stderrFormatterWith(array $env): ?string
{
    $saved = [];
    foreach ($env as $name => $value) {
        $saved[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
        foreach (['_SERVER', '_ENV'] as $bag) {
            if ($value === null) {
                unset($GLOBALS[$bag][$name]);
            } else {
                $GLOBALS[$bag][$name] = $value;
            }
        }
        putenv($value === null ? $name : "{$name}={$value}");
    }
    try {
        $config = require config_path('logging.php');
    } finally {
        foreach ($saved as $name => [$server, $environment, $process]) {
            foreach (['_SERVER' => $server, '_ENV' => $environment] as $bag => $old) {
                if ($old === null) {
                    unset($GLOBALS[$bag][$name]);
                } else {
                    $GLOBALS[$bag][$name] = $old;
                }
            }
            putenv($process === false ? $name : "{$name}={$process}");
        }
    }

    return $config['channels']['stderr']['formatter'];
}

it('defaults the stderr formatter by environment when LOG_FORMAT is unset', function (string $appEnv, ?string $expected) {
    expect(stderrFormatterWith(['LOG_FORMAT' => null, 'APP_ENV' => $appEnv]))->toBe($expected);
})->with([
    'staging' => ['staging', StructuredLogFormatter::class],
    'production' => ['production', StructuredLogFormatter::class],
    'local' => ['local', null],
]);

it('fails loudly on an unknown LOG_FORMAT instead of silently using the line format', function () {
    expect(fn () => stderrFormatterWith(['LOG_FORMAT' => 'jsno', 'APP_ENV' => 'production']))
        ->toThrow(InvalidArgumentException::class, 'LOG_FORMAT must be one of: json, line (got "jsno")');
});
