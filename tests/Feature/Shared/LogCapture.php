<?php

use Illuminate\Support\Facades\Log;
use Monolog\Formatter\JsonFormatter;

// Helper of the tests that read the log: points the default channel at a temporary file, one JSON record per line,
// context and `extra` (the Context facade's data) included. Each test file requires it, so a file can be run alone.

/** @return non-empty-string The path of the file the records go to. */
function captureLog(): string
{
    $path = tempnam(sys_get_temp_dir(), 'log');
    config([
        'logging.default' => 'captured',
        'logging.channels.captured' => ['driver' => 'single', 'path' => $path, 'level' => 'debug', 'formatter' => JsonFormatter::class, 'replace_placeholders' => false],
    ]);
    Log::forgetChannel('captured');

    return $path;
}

/** @return list<array<string, mixed>> */
function capturedRecords(string $path): array
{
    /** @var list<array<string, mixed>> */
    return array_map(static fn (string $line): array => (array) json_decode($line, true), array_values(array_filter(explode("\n", (string) file_get_contents($path)))));
}
