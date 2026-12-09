<?php

namespace App\Modules\Knowledge\Retrieval;

use App\Modules\Knowledge\Enums\DocumentTopic;
use InvalidArgumentException;
use JsonException;

/**
 * The golden set for the retrieval over dealer documents: questions labelled with a class and a rule that says
 * which chunks are relevant, evaluated against the database at run time (the documents of `make seed-docs` are
 * deterministic, so the rules name figures the seeder is known to write). Format and design: docs/rag.md.
 *
 *   fact        a question that shares its words with the document, the figure included
 *   paraphrase  the same kind of question in other words (no shared stemmed word, proved by a test)
 *   filtered    a generic question scoped by a dealer or topic filter
 *   boundary    the answer needs both halves of a sentence that a paragraph break cuts in two
 */
final readonly class GoldenSet
{
    public const array CLASSES = ['fact', 'paraphrase', 'filtered', 'boundary'];

    /** The longest question the API accepts; a longer one could not be asked. */
    private const int MAX_QUESTION = 200;

    /** @param  non-empty-list<GoldenQuestion>  $questions */
    private function __construct(public array $questions) {}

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

        $questions = [];
        foreach (array_values($entries) as $i => $entry) {
            $question = self::parse($entry, $i);
            if (isset($questions[$question->id])) {
                throw new InvalidArgumentException("Golden question [{$question->id}]: duplicate id.");
            }
            $questions[$question->id] = $question;
        }

        return new self(array_values($questions));
    }

    private static function parse(mixed $entry, int $index): GoldenQuestion
    {
        $where = '#'.($index + 1);
        if (! is_array($entry)) {
            throw new InvalidArgumentException("Golden question {$where}: must be an object.");
        }

        $id = $entry['id'] ?? null;
        if (! is_string($id) || preg_match('/^[a-z0-9-]+$/', $id) !== 1) {
            throw new InvalidArgumentException("Golden question {$where}: id must be a string of a-z, 0-9 and hyphens.");
        }
        $where = "[{$id}]";

        $class = $entry['class'] ?? null;
        if (! is_string($class) || ! in_array($class, self::CLASSES, true)) {
            throw new InvalidArgumentException("Golden question {$where}: class must be one of ".implode(', ', self::CLASSES).'.');
        }

        $text = $entry['question'] ?? null;
        if (! is_string($text) || trim($text) === '') {
            throw new InvalidArgumentException("Golden question {$where}: question must be a non-empty string.");
        }
        if (mb_strlen(trim($text)) > self::MAX_QUESTION) {
            throw new InvalidArgumentException("Golden question {$where}: question must be at most ".self::MAX_QUESTION.' characters.');
        }

        $filters = $entry['filters'] ?? [];
        if (! is_array($filters)) {
            throw new InvalidArgumentException("Golden question {$where}: filters must be an object.");
        }
        foreach (array_keys($filters) as $name) {
            if (! in_array($name, ['dealer_id', 'topic'], true)) {
                throw new InvalidArgumentException("Golden question {$where}: filter [{$name}] is not a known filter (dealer_id, topic).");
            }
        }

        $relevant = $entry['relevant'] ?? null;
        if (! is_array($relevant) || $relevant === []) {
            throw new InvalidArgumentException("Golden question {$where}: relevant must be an object with the rule.");
        }

        return new GoldenQuestion(
            $id, $class, trim($text),
            self::dealerId($filters['dealer_id'] ?? null, "Golden question {$where}: filter [dealer_id] must be a positive integer."),
            self::topic($filters['topic'] ?? null, "Golden question {$where}: filter [topic] must be one of the document topics."),
            self::rule($relevant, $where),
        );
    }

    /** @param  array<mixed>  $relevant */
    private static function rule(array $relevant, string $where): RelevanceRule
    {
        foreach (array_keys($relevant) as $key) {
            if (! in_array($key, ['dealer_id', 'topic', 'contains'], true)) {
                throw new InvalidArgumentException("Golden question {$where}: rule key [{$key}] is not known (dealer_id, topic, contains).");
            }
        }

        $contains = $relevant['contains'] ?? null;
        if (! is_array($contains) || $contains === [] || array_filter($contains, static fn (mixed $v): bool => is_string($v) && trim($v) !== '') !== $contains) {
            throw new InvalidArgumentException("Golden question {$where}: rule contains must be a non-empty list of non-empty strings.");
        }

        /** @var non-empty-list<string> $strings */
        $strings = array_values($contains);

        return new RelevanceRule(
            self::dealerId($relevant['dealer_id'] ?? null, "Golden question {$where}: rule dealer_id must be a positive integer."),
            self::topic($relevant['topic'] ?? null, "Golden question {$where}: rule topic [".(is_scalar($relevant['topic'] ?? null) ? $relevant['topic'] : '?').'] must be one of the document topics.'),
            $strings,
        );
    }

    private static function dealerId(mixed $value, string $message): ?int
    {
        if ($value === null) {
            return null;
        }
        if (! is_int($value) || $value < 1) {
            throw new InvalidArgumentException($message);
        }

        return $value;
    }

    private static function topic(mixed $value, string $message): ?DocumentTopic
    {
        if ($value === null) {
            return null;
        }

        return (is_string($value) ? DocumentTopic::tryFrom($value) : null) ?? throw new InvalidArgumentException($message);
    }
}
