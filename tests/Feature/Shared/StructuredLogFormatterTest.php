<?php

use App\Shared\Events\PoisonMessage;
use App\Shared\Llm\LlmServerError;
use App\Shared\Logging\StructuredLogFormatter;
use Illuminate\Database\QueryException;
use Monolog\Level;
use Monolog\LogRecord;

// What the StructuredLogFormatter (ADR 0073) writes for an exception and for hostile context values.

/** @param array<string, mixed> $context */
function formatRecord(array $context, string $message = 'Something happened.'): string
{
    return (new StructuredLogFormatter)->format(new LogRecord(new DateTimeImmutable, 'test', Level::Error, $message, $context));
}

/** @return array<string, mixed> */
function decodeLine(string $line): array
{
    expect(substr_count($line, "\n"))->toBe(1);
    $decoded = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    expect($decoded)->toBeArray();

    return $decoded;
}

const PII = ['Jane Buyer', 'jane.buyer@buyer.example', '12 Elm Street'];

it('writes no message of an exception that is not a payload-free project exception', function (Throwable $e) {
    $line = formatRecord(['exception' => $e]);

    foreach (PII as $needle) {
        expect($line)->not->toContain($needle);
    }
    $exception = decodeLine($line)['exception'];
    expect($exception['class'])->toBe($e::class)->and($exception['file'])->toBeString()->and($exception['trace'])->toBeArray();
})->with([
    'query exception' => [fn () => new QueryException('pgsql', 'insert into leads (name, email, address) values (?, ?, ?)', ['Jane Buyer', 'jane.buyer@buyer.example', '12 Elm Street'], new PDOException('SQLSTATE[23505]: Unique violation: Jane Buyer'))],
    'generic exception' => [fn () => new RuntimeException('Cannot mail Jane Buyer <jane.buyer@buyer.example>, 12 Elm Street')],
]);

it('applies the same rule to every exception of a previous chain', function () {
    $e = new RuntimeException('outer', 0, new LogicException('inner: Jane Buyer jane.buyer@buyer.example', 7, new DomainException('12 Elm Street')));

    $line = formatRecord(['exception' => $e]);

    foreach (PII as $needle) {
        expect($line)->not->toContain($needle);
    }
    $exception = decodeLine($line)['exception'];
    expect($exception['previous']['class'])->toBe(LogicException::class)
        ->and($exception['previous']['previous']['class'])->toBe(DomainException::class);
});

it('keeps the sanitised message of a whitelisted project exception', function (Throwable $e, string $expected) {
    $exception = decodeLine(formatRecord(['exception' => $e]))['exception'];

    expect($exception['message'])->toContain($expected)->not->toContain('jane.buyer@buyer.example');
})->with([
    'poison message' => [fn () => new PoisonMessage('Unknown event type lead.created.v9 for jane.buyer@buyer.example'), 'Unknown event type lead.created.v9 for [email]'],
    'llm exception' => [fn () => new LlmServerError('Overloaded, status 529'), 'Overloaded, status 529'],
]);

it('never throws and writes one valid JSON line for invalid UTF-8 in the message', function () {
    $decoded = decodeLine(formatRecord(['k' => "bad \xB1\x31 bytes"], "broken \xC3\x28 message"));

    expect($decoded['message'])->toBeString()->and($decoded['context']['k'])->toBeString();
});

it('writes a closure and a resource in the context as plain text', function () {
    $handle = fopen('php://memory', 'r');
    $decoded = decodeLine(formatRecord(['fn' => fn () => 'secret', 'res' => $handle, 'obj' => (object) ['password' => 'hunter2']]));
    fclose($handle);

    expect($decoded['context']['fn'])->toBeString()->and($decoded['context']['res'])->toBeString()
        ->and(json_encode($decoded))->not->toContain('hunter2');
});

it('survives a deep and a self-referencing context', function () {
    $deep = 'leaf';
    for ($i = 0; $i < 50; $i++) {
        $deep = [$deep];
    }
    $loop = ['a' => 1];
    $loop['self'] = &$loop;
    $object = new stdClass;
    $object->self = $object;

    $decoded = decodeLine(formatRecord(['deep' => $deep, 'loop' => $loop, 'object' => $object]));

    expect($decoded['message'])->toBe('Something happened.')->and($decoded)->toHaveKey('context');
});

it('cuts a very long string with a visible marker, in the message and in the context', function () {
    $decoded = decodeLine(formatRecord(['big' => str_repeat('x', 100000)], str_repeat('m', 100000)));

    expect(strlen((string) $decoded['message']))->toBeLessThan(10000)->and($decoded['message'])->toContain('[truncated')
        ->and(strlen((string) $decoded['context']['big']))->toBeLessThan(10000)->and($decoded['context']['big'])->toContain('[truncated');
});

it('falls back to a fixed JSON line when formatting fails', function () {
    $hostile = new class implements JsonSerializable
    {
        public function jsonSerialize(): never
        {
            throw new RuntimeException('boom Jane Buyer');
        }
    };

    $line = formatRecord(['hostile' => $hostile]);

    expect(decodeLine($line))->toHaveKey('message')->and($line)->not->toContain('Jane Buyer');
});
