<?php

use App\Modules\Listings\Retrieval\GoldenSet;

/** Writes a golden set file with the given queries and returns its path. */
function goldenFile(array $queries): string
{
    $path = tempnam(sys_get_temp_dir(), 'golden');
    file_put_contents($path, json_encode(['queries' => $queries], JSON_THROW_ON_ERROR));

    return $path;
}

/** @return array<string, mixed> */
function goldenEntry(array $override = []): array
{
    return [
        'id' => 'kw-rav4', 'class' => 'keyword', 'query' => 'RAV4', 'filters' => ['make' => 'Toyota'],
        'relevant' => [['column' => 'model', 'in' => ['RAV4']], ['description_contains' => 'heated seats']],
        ...$override,
    ];
}

it('loads a valid file', function () {
    $set = GoldenSet::load(goldenFile([goldenEntry(), goldenEntry(['id' => 'two', 'class' => 'paraphrase', 'filters' => []])]));

    expect($set->queries)->toHaveCount(2)
        ->and($set->queries[0]->id)->toBe('kw-rav4')
        ->and($set->queries[0]->class)->toBe('keyword')
        ->and($set->queries[0]->query)->toBe('RAV4')
        ->and($set->queries[0]->filters)->toBe(['make' => 'Toyota'])
        ->and($set->queries[0]->rules)->toHaveCount(2);
});

it('loads the committed golden set: at least 40 queries in the four classes', function () {
    $set = GoldenSet::load(dirname(__DIR__, 3).'/resources/retrieval/golden-queries.json');
    $classes = array_count_values(array_map(fn ($q) => $q->class, $set->queries));

    expect(count($set->queries))->toBeGreaterThanOrEqual(40)
        ->and(array_keys($classes))->toEqualCanonicalizing(['keyword', 'attribute_feature', 'paraphrase', 'filtered']);
});

it('rejects a malformed entry', function (string $why, array $entry, string $message) {
    expect(fn () => GoldenSet::load(goldenFile([$entry])))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'missing id' => ['id', array_diff_key(goldenEntry(), ['id' => 1]), 'id'],
    'unknown class' => ['class', goldenEntry(['class' => 'fuzzy']), 'class'],
    'empty query' => ['query', goldenEntry(['query' => ' ']), 'query'],
    'unknown filter' => ['filter', goldenEntry(['filters' => ['colour' => 'red']]), 'colour'],
    'no rules' => ['rules', goldenEntry(['relevant' => []]), 'relevant'],
    'unknown rule' => ['rule', goldenEntry(['relevant' => [['colour_is' => 'red']]]), 'rule'],
    'rule with two shapes' => ['rule', goldenEntry(['relevant' => [['title_contains' => 'a', 'description_contains' => 'b']]]), 'rule'],
    'unknown column' => ['column', goldenEntry(['relevant' => [['column' => 'price_cents', 'in' => [1]]]]), 'column'],
    'empty in list' => ['in', goldenEntry(['relevant' => [['column' => 'make', 'in' => []]]]), 'in'],
    'non-string phrase' => ['phrase', goldenEntry(['relevant' => [['title_contains' => 7]]]), 'title_contains'],
]);

it('rejects a duplicate id, an empty set and a file that is not JSON', function () {
    expect(fn () => GoldenSet::load(goldenFile([goldenEntry(), goldenEntry()])))->toThrow(InvalidArgumentException::class, 'duplicate')
        ->and(fn () => GoldenSet::load(goldenFile([])))->toThrow(InvalidArgumentException::class, 'queries')
        ->and(function () {
            $path = tempnam(sys_get_temp_dir(), 'golden');
            file_put_contents($path, '{nope');
            GoldenSet::load($path);
        })->toThrow(InvalidArgumentException::class, 'JSON')
        ->and(fn () => GoldenSet::load('/nonexistent/golden.json'))->toThrow(InvalidArgumentException::class, 'read');
});

it('loads a committed golden set per target language: at least 25 queries in the four classes', function (string $file) {
    $set = GoldenSet::load(dirname(__DIR__, 3)."/resources/retrieval/{$file}");
    $classes = array_count_values(array_map(fn ($q) => $q->class, $set->queries));

    expect(count($set->queries))->toBeGreaterThanOrEqual(25)
        ->and(array_keys($classes))->toEqualCanonicalizing(['keyword', 'attribute_feature', 'paraphrase', 'filtered']);
})->with(['golden-queries-fr.json', 'golden-queries-es.json']);

it('reuses the relevance rules and filters of the English set, so relevance does not depend on the language', function (string $file) {
    $english = [];
    foreach (GoldenSet::load(dirname(__DIR__, 3).'/resources/retrieval/golden-queries.json')->queries as $query) {
        $english[$query->id] = $query;
    }

    foreach (GoldenSet::load(dirname(__DIR__, 3)."/resources/retrieval/{$file}")->queries as $query) {
        expect($english)->toHaveKey($query->id)
            ->and($query->class)->toBe($english[$query->id]->class)
            ->and($query->filters)->toBe($english[$query->id]->filters)
            ->and($query->rules)->toEqual($english[$query->id]->rules);
    }
})->with(['golden-queries-fr.json', 'golden-queries-es.json']);

it('has the same queries in the French and the Spanish set, written in each language', function () {
    $fr = GoldenSet::load(dirname(__DIR__, 3).'/resources/retrieval/golden-queries-fr.json')->queries;
    $es = GoldenSet::load(dirname(__DIR__, 3).'/resources/retrieval/golden-queries-es.json')->queries;

    expect(array_map(fn ($q) => $q->id, $fr))->toBe(array_map(fn ($q) => $q->id, $es))
        // At least the paraphrases and the attribute queries are worded differently.
        ->and(count(array_filter($fr, fn ($q, $i) => $q->query !== $es[$i]->query, ARRAY_FILTER_USE_BOTH)))->toBeGreaterThan(25);
});
