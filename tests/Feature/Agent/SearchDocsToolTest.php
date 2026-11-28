<?php

use App\Modules\Agent\Tools\InputValidator;
use App\Modules\Agent\Tools\SearchDocsTool;
use App\Modules\Agent\Tools\ToolRegistry;
use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Knowledge\Retrieval\Citation;
use App\Modules\Listings\Models\Dealer;

require_once __DIR__.'/Helpers.php';

it('describes search_docs with a schema that validates its input', function () {
    $tool = app(SearchDocsTool::class);
    $validator = new InputValidator;

    expect($tool->name())->toBe('search_docs')
        ->and($tool->description())->not->toBe('')
        ->and($validator->errors($tool->inputSchema(), ['question' => 'How long is the warranty?']))->toBe([])
        ->and($validator->errors($tool->inputSchema(), ['question' => 'q', 'dealer_id' => 3, 'topic' => 'warranty', 'limit' => 5]))->toBe([])
        ->and($validator->errors($tool->inputSchema(), []))->not->toBe([])
        ->and($validator->errors($tool->inputSchema(), ['question' => 'q', 'limit' => 6]))->not->toBe([])
        ->and($validator->errors($tool->inputSchema(), ['question' => 'q', 'topic' => 'gossip']))->not->toBe([])
        ->and($validator->errors($tool->inputSchema(), ['question' => 'q', 'dealer_id' => 0]))->not->toBe([])
        ->and($validator->errors($tool->inputSchema(), ['question' => str_repeat('q', 201)]))->not->toBe([])
        ->and($validator->errors($tool->inputSchema(), ['question' => 'q', 'mode' => 'vector']))->not->toBe([]);
});

it('returns passages as wrapped text with the citation that locates them', function () {
    $dealer = Dealer::factory()->create();
    $document = agentDocument('The powertrain warranty lasts five years or one hundred thousand kilometres.', $dealer->id, DocumentTopic::Warranty, 'Warranty terms');

    $result = app(SearchDocsTool::class)->execute(['question' => 'how long is the powertrain warranty']);
    $data = decodeToolContent($result->content);

    expect($result->isError)->toBeFalse()
        ->and($data['passages'])->toHaveCount(1);

    /** @var array{passages: list<array<string, mixed>>} $data */
    $passage = $data['passages'][0];
    $score = $passage['score'];
    unset($passage['score']);

    expect($passage)->toBe([
        'text' => '<untrusted_data>The powertrain warranty lasts five years or one hundred thousand kilometres.</untrusted_data>',
        'citation' => [
            'document_id' => $document->id,
            'document_title' => '<untrusted_data>Warranty terms</untrusted_data>',
            'dealer_id' => $dealer->id,
            'topic' => 'warranty',
            'chunk_position' => 0,
            'start_offset' => 0,
            'end_offset' => mb_strlen($document->body),
            'content_hash' => hash('sha256', $document->body),
        ],
    ])
        ->and($score)->toBeFloat()->toBeGreaterThan(0)
        ->and($result->citations)->toHaveCount(1)
        ->and($result->citations[0])->toBeInstanceOf(Citation::class)
        ->and($result->citations[0]->documentId)->toBe($document->id)
        ->and($result->citations[0]->contentHash)->toBe(hash('sha256', $document->body));
});

it('filters by dealer and by topic', function () {
    $dealerA = Dealer::factory()->create();
    $dealerB = Dealer::factory()->create();
    agentDocument('Our return window is seven days after delivery.', $dealerA->id, DocumentTopic::Returns);
    $b = agentDocument('Our return window is fourteen days after delivery.', $dealerB->id, DocumentTopic::Returns);
    $service = agentDocument('Our return window for service parts is thirty days.', $dealerB->id, DocumentTopic::Service);

    $byDealer = app(SearchDocsTool::class)->execute(['question' => 'return window', 'dealer_id' => $dealerB->id, 'topic' => 'returns']);
    $byTopic = app(SearchDocsTool::class)->execute(['question' => 'return window', 'topic' => 'service']);

    expect(array_map(fn (Citation $c): int => $c->documentId, $byDealer->citations))->toBe([$b->id])
        ->and(array_map(fn (Citation $c): int => $c->documentId, $byTopic->citations))->toBe([$service->id]);
});

it('returns at most the requested number of passages, three by default', function () {
    foreach (range(1, 8) as $i) {
        agentDocument("Warranty note {$i}: the warranty covers the engine.", null, DocumentTopic::Warranty, "Note {$i}");
    }

    $default = app(SearchDocsTool::class)->execute(['question' => 'warranty engine']);
    $max = app(SearchDocsTool::class)->execute(['question' => 'warranty engine', 'limit' => 5]);

    expect($default->citations)->toHaveCount(3)
        ->and($max->citations)->toHaveCount(5);
});

it('returns an empty list, not an error, when no passage exists', function () {
    $result = app(SearchDocsTool::class)->execute(['question' => 'anything at all']);

    expect($result->isError)->toBeFalse()
        ->and($result->content)->toBe('{"passages":[]}')
        ->and($result->citations)->toBe([]);
});

it('reports only the passages that fit the byte cap', function () {
    foreach (range(1, 4) as $i) {
        agentDocument("Warranty note {$i} covers the engine and the gearbox.", null, DocumentTopic::Warranty, "Note {$i}");
    }
    config(['agent.tools.max_result_bytes' => 900]);

    $result = app(SearchDocsTool::class)->execute(['question' => 'warranty engine', 'limit' => 4]);
    $data = decodeToolContent($result->content);

    expect(strlen($result->content))->toBeLessThanOrEqual(900)
        ->and($data['truncated'])->toBeTrue()
        ->and($result->citations)->toHaveCount(count((array) $data['passages']))
        ->and(count($result->citations))->toBeLessThan(4);
});

it('does not run more queries for more passages', function () {
    foreach (range(1, 6) as $i) {
        agentDocument("Warranty note {$i}: the warranty covers the engine.", null, DocumentTopic::Warranty, "Note {$i}");
    }
    $tool = app(SearchDocsTool::class);

    $one = agentQueriesDuring(fn () => $tool->execute(['question' => 'warranty engine', 'limit' => 1]));
    $five = agentQueriesDuring(fn () => $tool->execute(['question' => 'warranty engine', 'limit' => 5]));

    expect($five)->toBe($one);
});

it('binds a registry with the four read-only tools', function () {
    $registry = app(ToolRegistry::class);

    $definitions = $registry->definitions(['search_listings', 'get_listing', 'compare_listings', 'search_docs']);

    expect(array_map(fn ($d): string => $d->name, $definitions))->toBe(['search_listings', 'get_listing', 'compare_listings', 'search_docs']);
});
