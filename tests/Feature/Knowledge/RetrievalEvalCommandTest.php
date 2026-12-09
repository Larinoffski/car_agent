<?php

use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Knowledge\Models\DealerDocument;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Helpers.php';

/** @param  list<array<string, mixed>>  $questions */
function knowledgeEvalFile(array $questions): string
{
    $path = tempnam(sys_get_temp_dir(), 'golden');
    file_put_contents($path, json_encode(['queries' => $questions], JSON_THROW_ON_ERROR));

    return $path;
}

/** @return list<array<string, mixed>> Questions of every class over the three-topic document. */
function knowledgeEvalQuestions(DealerDocument $document): array
{
    $rule = ['dealer_id' => $document->dealer_id, 'topic' => $document->topic->value];

    return [
        ['id' => 'fact-1', 'class' => 'fact', 'question' => 'zephyr engine powertrain warranty', 'filters' => [], 'relevant' => [...$rule, 'contains' => ['zephyr engine']]],
        ['id' => 'paraphrase-1', 'class' => 'paraphrase', 'question' => 'automobile motor protection', 'filters' => ['dealer_id' => $document->dealer_id], 'relevant' => [...$rule, 'contains' => ['zephyr engine']]],
        ['id' => 'filtered-1', 'class' => 'filtered', 'question' => 'quasar loan interest', 'filters' => ['topic' => $document->topic->value], 'relevant' => [...$rule, 'contains' => ['quasar loan']]],
        ['id' => 'boundary-1', 'class' => 'boundary', 'question' => 'zephyr engine', 'filters' => [], 'relevant' => [...$rule, 'contains' => ['zephyr engine', 'quasar loan']]],
    ];
}

/** @param  array<string, mixed>  $options */
function knowledgeEvalOutput(array $options): string
{
    Artisan::call('knowledge:retrieval-eval', $options);

    return Artisan::output();
}

beforeEach(function () {
    config(['knowledge.chunking.size' => 150, 'knowledge.chunking.overlap' => 0]);
});

it('prints the metrics per mode and class', function () {
    $document = indexedDocument(threeTopicBody(), ['topic' => DocumentTopic::Warranty]);

    $output = knowledgeEvalOutput(['--file' => knowledgeEvalFile(knowledgeEvalQuestions($document))]);

    expect($output)->toContain('# Knowledge retrieval evaluation: 4 questions, 1 documents, 3 chunks')
        ->toContain('top 5')
        ->toContain('| mode | question class | questions | empty results | unanswerable | recall@5 | MRR@5 | nDCG@5 | document hit@5 |')
        ->toContain('| chance | fact | 1 |')
        ->toContain('| fulltext | fact | 1 |')
        ->toContain('| vector | boundary | 1 |')
        ->toContain('| hybrid | all | 4 |');
});

it('scores the questions it can answer and counts the one the chunking cut', function () {
    $document = indexedDocument(threeTopicBody(), ['topic' => DocumentTopic::Warranty]);

    $output = knowledgeEvalOutput(['--file' => knowledgeEvalFile(knowledgeEvalQuestions($document)), '--modes' => 'fulltext']);

    // fact: relevant chunk first. boundary: the two phrases are in different chunks, so no chunk has the answer.
    expect($output)->toContain('| fulltext | fact | 1 | 0 | 0 | 1.000 | 1.000 | 1.000 | 1.000 |')
        ->toContain('| fulltext | boundary | 1 | 0 | 1 | 0.000 | 0.000 | 0.000 | 1.000 |')
        ->toContain('| fulltext | paraphrase | 1 | 1 | 0 | 0.000 | 0.000 | 0.000 | 0.000 |');
});

it('prints what a random ranking would score next to the modes', function () {
    $document = indexedDocument(threeTopicBody(), ['topic' => DocumentTopic::Warranty]);

    $output = knowledgeEvalOutput(['--file' => knowledgeEvalFile(knowledgeEvalQuestions($document)), '--modes' => 'fulltext']);

    // Three chunks, k = 5: a random ranking returns all of them, so the one relevant chunk is certain to be in it.
    expect($output)->toContain('| chance | fact | 1 | 0 | 0 | 1.000 |');
});

it('prints the same numbers on every run', function () {
    $document = indexedDocument(threeTopicBody(), ['topic' => DocumentTopic::Warranty]);
    $file = knowledgeEvalFile(knowledgeEvalQuestions($document));

    expect(knowledgeEvalOutput(['--file' => $file]))->toBe(knowledgeEvalOutput(['--file' => $file]));
});

it('runs only the modes it is asked for', function () {
    $document = indexedDocument(threeTopicBody(), ['topic' => DocumentTopic::Warranty]);

    $output = knowledgeEvalOutput(['--file' => knowledgeEvalFile(knowledgeEvalQuestions($document)), '--modes' => 'hybrid']);

    expect($output)->toContain('| hybrid | fact |')->not->toContain('| fulltext |')->not->toContain('| vector |');
});

it('measures the exact search when asked, and says so', function () {
    $document = indexedDocument(threeTopicBody(), ['topic' => DocumentTopic::Warranty]);
    $file = knowledgeEvalFile(knowledgeEvalQuestions($document));

    $exact = knowledgeEvalOutput(['--file' => $file, '--exact' => true]);

    expect($exact)->toContain('exact search (no index scan)')
        ->and(knowledgeEvalOutput(['--file' => $file]))->toContain('HNSW index scan');
});

it('re-indexes with the chunk size and overlap it is given, and reports the chunking', function () {
    $document = indexedDocument(threeTopicBody(), ['topic' => DocumentTopic::Warranty]);
    $file = knowledgeEvalFile(knowledgeEvalQuestions($document));

    $output = knowledgeEvalOutput(['--file' => $file, '--chunk-size' => 400, '--overlap' => 50, '--modes' => 'fulltext']);

    expect($output)->toContain('chunking 400:50')
        ->toContain('1 chunks')
        ->and(DealerDocument::query()->value('chunked_with'))->toBe('400:50')
        // The one chunk now holds both phrases, so the boundary question is answerable.
        ->and($output)->toContain('| fulltext | boundary | 1 | 0 | 0 | 1.000 |');
});

it('compares chunk sizes and overlaps in a sweep and puts the configured chunking back', function () {
    $document = indexedDocument(threeTopicBody(), ['topic' => DocumentTopic::Warranty]);

    $output = knowledgeEvalOutput(['--file' => knowledgeEvalFile(knowledgeEvalQuestions($document)), '--sweep' => '100:0,400:0,400:50']);

    expect($output)->toContain('| chunk size | overlap | chunks | avg chars | index s |')
        ->toContain('| 100 | 0 |')
        ->toContain('| 400 | 0 | 1 |')
        ->toContain('| 400 | 50 | 1 |')
        ->and(DealerDocument::query()->value('chunked_with'))->toBe('150:0')
        ->and(DB::table('document_chunks')->count())->toBe(3);
});

it('can rebuild the HNSW index first', function () {
    $document = indexedDocument(threeTopicBody(), ['topic' => DocumentTopic::Warranty]);

    expect(knowledgeEvalOutput(['--file' => knowledgeEvalFile(knowledgeEvalQuestions($document)), '--rebuild-index' => true]))->toContain('| hybrid | all | 4 |');
});

it('applies the parser, RRF k and candidate overrides to its run only', function () {
    $document = indexedDocument(threeTopicBody(), ['topic' => DocumentTopic::Warranty]);

    $output = knowledgeEvalOutput(['--file' => knowledgeEvalFile(knowledgeEvalQuestions($document)), '--parser' => 'or', '--rrf-k' => 10, '--candidates' => 7, '--modes' => 'hybrid']);

    expect($output)->toContain('parser or')->toContain('RRF k 10')->toContain('candidates 7');
});

it('fails with a message for an unknown mode, a bad file or option, and a question without a relevant document', function () {
    $document = indexedDocument(threeTopicBody(), ['topic' => DocumentTopic::Warranty]);
    $file = knowledgeEvalFile(knowledgeEvalQuestions($document));

    expect(Artisan::call('knowledge:retrieval-eval', ['--file' => $file, '--modes' => 'semantic']))->toBe(1)
        ->and(Artisan::output())->toContain('Unknown mode [semantic]')
        ->and(Artisan::call('knowledge:retrieval-eval', ['--file' => '/nonexistent.json']))->toBe(1)
        ->and(Artisan::call('knowledge:retrieval-eval', ['--file' => $file, '--rrf-k' => 0]))->toBe(1)
        ->and(Artisan::call('knowledge:retrieval-eval', ['--file' => $file, '--sweep' => '100']))->toBe(1)
        ->and(Artisan::call('knowledge:retrieval-eval', ['--file' => $file, '--chunk-size' => 100, '--overlap' => 100]))->toBe(1);

    $missing = knowledgeEvalFile([['id' => 'x', 'class' => 'fact', 'question' => 'zephyr', 'filters' => [], 'relevant' => ['contains' => ['never written']]]]);

    expect(Artisan::call('knowledge:retrieval-eval', ['--file' => $missing]))->toBe(1)
        ->and(Artisan::output())->toContain('no relevant document');
});

it('refuses to run without documents', function () {
    expect(Artisan::call('knowledge:retrieval-eval', ['--file' => knowledgeEvalFile([['id' => 'x', 'class' => 'fact', 'question' => 'q', 'filters' => [], 'relevant' => ['contains' => ['y']]]])]))->toBe(1)
        ->and(Artisan::output())->toContain('no indexed chunks');
});
