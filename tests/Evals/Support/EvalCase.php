<?php

namespace Tests\Evals\Support;

use InvalidArgumentException;
use JsonException;

/**
 * One eval case: a user message, the tools the run may use, the recorded model turns that the fake client replays
 * and what the run is expected to do. A case is a JSON file in tests/Fixtures/llm, named after its id.
 */
final readonly class EvalCase
{
    private const array KEYS = ['description', 'user_message', 'history', 'allowed_tools', 'config', 'turns', 'expect'];

    /**
     * @param  list<string>  $allowedTools
     * @param  list<array<mixed>>  $turns  Recorded model turns; a live run ignores them.
     * @param  array<string, mixed>  $expect
     * @param  array<string, mixed>  $config  Config overrides for this case, key => value.
     * @param  list<array{role: string, text: string}>  $history
     */
    private function __construct(
        public string $id,
        public string $description,
        public string $userMessage,
        public array $history,
        public array $allowedTools,
        public array $config,
        public array $turns,
        public array $expect,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(string $id, array $data): self
    {
        foreach (array_keys($data) as $key) {
            if (! in_array($key, self::KEYS, true)) {
                throw new InvalidArgumentException("Eval case [{$id}]: unknown key [{$key}].");
            }
        }
        foreach (['description', 'user_message', 'allowed_tools', 'turns', 'expect'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidArgumentException("Eval case [{$id}]: missing [{$key}].");
            }
        }

        /** @var list<string> $allowed */
        $allowed = array_values((array) $data['allowed_tools']);
        /** @var list<array<mixed>> $turns */
        $turns = array_values((array) $data['turns']);
        /** @var array<string, mixed> $expect */
        $expect = (array) $data['expect'];
        /** @var array<string, mixed> $config */
        $config = (array) ($data['config'] ?? []);
        /** @var list<array{role: string, text: string}> $history */
        $history = array_values((array) ($data['history'] ?? []));

        return new self($id, (string) $data['description'], (string) $data['user_message'], $history, $allowed, $config, $turns, $expect);
    }

    /** @return list<self> Every case of the fixtures, ordered by id. */
    public static function all(): array
    {
        $files = glob(self::directory().'/*.json') ?: [];
        sort($files);

        return array_map(static function (string $file): self {
            try {
                /** @var array<string, mixed> $data */
                $data = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new InvalidArgumentException("The eval case file [{$file}] is not valid JSON: {$e->getMessage()}", 0, $e);
            }

            return self::fromArray(basename($file, '.json'), $data);
        }, $files);
    }

    public static function directory(): string
    {
        return dirname(__DIR__, 2).'/Fixtures/llm';
    }
}
