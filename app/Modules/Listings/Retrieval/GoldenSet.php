<?php

namespace App\Modules\Listings\Retrieval;

use InvalidArgumentException;
use JsonException;

/**
 * The golden set: queries labelled with a class and a rule that says which listings are relevant, evaluated against
 * the database at run time (the data of `make seed` is deterministic, so the rules are conditions on attributes
 * and on phrases the seeder is known to write). Format and design: docs/retrieval-eval.md.
 */
final readonly class GoldenSet
{
    public const array CLASSES = ['keyword', 'attribute_feature', 'paraphrase', 'filtered'];

    private const array FILTERS = ['make', 'model', 'body_type', 'transmission', 'fuel_type', 'dealer_id'];

    /** @param  non-empty-list<GoldenQuery>  $queries */
    private function __construct(public array $queries) {}

    public static function load(string $path): self
    {
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new InvalidArgumentException("Cannot read the golden set file [{$path}].");
        }

        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException("The golden set file [{$path}] is not valid JSON: {$e->getMessage()}", 0, $e);
        }

        $entries = is_array($data) ? ($data['queries'] ?? null) : null;
        if (! is_array($entries) || $entries === []) {
            throw new InvalidArgumentException('The golden set needs a non-empty list [queries].');
        }

        $queries = [];
        foreach (array_values($entries) as $i => $entry) {
            $query = self::parse($entry, $i);
            if (isset($queries[$query->id])) {
                throw new InvalidArgumentException("Golden query [{$query->id}]: duplicate id.");
            }
            $queries[$query->id] = $query;
        }

        return new self(array_values($queries));
    }

    private static function parse(mixed $entry, int $index): GoldenQuery
    {
        $where = '#'.($index + 1);
        if (! is_array($entry)) {
            throw new InvalidArgumentException("Golden query {$where}: must be an object.");
        }

        $id = $entry['id'] ?? null;
        if (! is_string($id) || preg_match('/^[a-z0-9-]+$/', $id) !== 1) {
            throw new InvalidArgumentException("Golden query {$where}: id must be a string of a-z, 0-9 and hyphens.");
        }
        $where = "[{$id}]";

        $class = $entry['class'] ?? null;
        if (! is_string($class) || ! in_array($class, self::CLASSES, true)) {
            throw new InvalidArgumentException("Golden query {$where}: class must be one of ".implode(', ', self::CLASSES).'.');
        }

        $text = $entry['query'] ?? null;
        if (! is_string($text) || trim($text) === '') {
            throw new InvalidArgumentException("Golden query {$where}: query must be a non-empty string.");
        }

        $filters = $entry['filters'] ?? [];
        if (! is_array($filters)) {
            throw new InvalidArgumentException("Golden query {$where}: filters must be an object.");
        }
        foreach ($filters as $name => $value) {
            if (! in_array($name, self::FILTERS, true) || ! (is_string($value) || is_int($value))) {
                throw new InvalidArgumentException("Golden query {$where}: filter [{$name}] is not a known filter with a string or integer value.");
            }
        }

        $relevant = $entry['relevant'] ?? null;
        if (! is_array($relevant) || $relevant === []) {
            throw new InvalidArgumentException("Golden query {$where}: relevant must be a non-empty list of rules.");
        }
        $rules = [];
        foreach ($relevant as $rule) {
            $rules[] = RelevanceRule::fromArray(is_array($rule) ? $rule : [], $where);
        }

        /** @var array<string, string|int> $filters */
        return new GoldenQuery($id, $class, trim($text), $filters, $rules);
    }
}
