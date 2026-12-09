<?php

use App\Modules\Agent\Llm\RuleBasedLlmClient;
use App\Shared\Embedding\Embedder;
use App\Shared\Embedding\FakeEmbedder;
use App\Shared\Embedding\OpenAiEmbedder;
use App\Shared\Events\EventBus;
use App\Shared\Events\LogEventBus;
use App\Shared\Events\RabbitMqEventBus;
use App\Shared\Llm\AnthropicLlmClient;
use App\Shared\Llm\FakeLlmClient;
use App\Shared\Llm\LlmClient;
use App\Shared\Llm\LlmRequest;
use App\Shared\Llm\LlmResponse;
use App\Shared\Llm\OpenAiLlmClient;
use App\Shared\Llm\ResilientLlmClient;
use App\Shared\Llm\StopReason;
use App\Shared\Llm\TextBlock;
use App\Shared\Llm\TracingLlmClient;
use App\Shared\Llm\Usage;
use App\Shared\Search\ElasticsearchScoutEngine;
use App\Shared\Translation\GlossaryTranslator;
use App\Shared\Translation\LlmTranslator;
use App\Shared\Translation\Translator;
use App\Shared\VectorStore\ElasticsearchVectorStore;
use App\Shared\VectorStore\PgvectorStore;
use App\Shared\VectorStore\QdrantVectorStore;
use App\Shared\VectorStore\VectorStore;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\DatabaseEngine;

/**
 * Resolves a contract after switching the config value that selects its implementation (ADR 0022).
 */
function resolveWith(string $contract, string $key, string $value): object
{
    config([$key => $value]);
    app()->forgetInstance($contract);
    $resolved = app($contract);

    return $resolved instanceof LlmClient ? undecorated($resolved) : $resolved;
}

/**
 * The implementation inside the tracing and resilient decorators of the LlmClient binding (ADR 0064, ADR 0065).
 */
function undecorated(LlmClient $client): LlmClient
{
    while ($client instanceof ResilientLlmClient || $client instanceof TracingLlmClient) {
        $inner = (new ReflectionProperty($client, 'inner'))->getValue($client);
        assert($inner instanceof LlmClient);
        $client = $inner;
    }

    return $client;
}

it('binds the configured implementation', function (string $contract, string $key, string $value, string $class) {
    expect(resolveWith($contract, $key, $value))->toBeInstanceOf($class);
})->with([
    'vector store: pgvector' => [VectorStore::class, 'vector.store', 'pgvector', PgvectorStore::class],
    'vector store: elasticsearch' => [VectorStore::class, 'vector.store', 'elasticsearch', ElasticsearchVectorStore::class],
    'vector store: qdrant' => [VectorStore::class, 'vector.store', 'qdrant', QdrantVectorStore::class],
    'embedder: fake' => [Embedder::class, 'embedding.provider', 'fake', FakeEmbedder::class],
    'embedder: openai' => [Embedder::class, 'embedding.provider', 'openai', OpenAiEmbedder::class],
    'llm: fake' => [LlmClient::class, 'llm.provider', 'fake', FakeLlmClient::class],
    'llm: rule_based' => [LlmClient::class, 'llm.provider', 'rule_based', RuleBasedLlmClient::class],
    'llm: anthropic' => [LlmClient::class, 'llm.provider', 'anthropic', AnthropicLlmClient::class],
    'llm: openai' => [LlmClient::class, 'llm.provider', 'openai', OpenAiLlmClient::class],
    'translator: glossary' => [Translator::class, 'translation.provider', 'glossary', GlossaryTranslator::class],
    'translator: llm' => [Translator::class, 'translation.provider', 'llm', LlmTranslator::class],
    'event bus: log' => [EventBus::class, 'eventbus.driver', 'log', LogEventBus::class],
    'event bus: rabbitmq' => [EventBus::class, 'eventbus.driver', 'rabbitmq', RabbitMqEventBus::class],
]);

it('defaults to the implementations that need no optional service or secret', function () {
    expect(config('vector.store'))->toBe('pgvector')
        ->and(config('embedding.provider'))->toBe('fake')
        ->and(config('embedding.dimensions'))->toBe(256)
        ->and(config('llm.provider'))->toBe('fake')
        ->and(config('translation.provider'))->toBe('glossary')
        ->and(config('eventbus.driver'))->toBe('log')
        ->and(config('scout.driver'))->toBe('database')
        ->and(app(VectorStore::class))->toBeInstanceOf(PgvectorStore::class)
        ->and(app(Embedder::class))->toBeInstanceOf(FakeEmbedder::class)
        ->and(undecorated(app(LlmClient::class)))->toBeInstanceOf(FakeLlmClient::class)
        ->and(app(Translator::class))->toBeInstanceOf(GlossaryTranslator::class)
        ->and(app(EventBus::class))->toBeInstanceOf(LogEventBus::class);
});

it('rejects an unknown driver name', function (string $contract, string $key) {
    resolveWith($contract, $key, 'nope');
})->with([
    [VectorStore::class, 'vector.store'],
    [Embedder::class, 'embedding.provider'],
    [LlmClient::class, 'llm.provider'],
    [Translator::class, 'translation.provider'],
    [EventBus::class, 'eventbus.driver'],
])->throws(InvalidArgumentException::class, 'Unknown value');

it('uses the Scout database engine by default and registers the Elasticsearch stub', function () {
    $manager = app(EngineManager::class);

    expect($manager->getDefaultDriver())->toBe('database')
        ->and($manager->driver('database'))->toBeInstanceOf(DatabaseEngine::class)
        ->and($manager->driver('elasticsearch'))->toBeInstanceOf(ElasticsearchScoutEngine::class);
});

it('keeps the scripted LLM queue within one request', function () {
    app(FakeLlmClient::class)->push(
        new LlmResponse(
            [new TextBlock('scripted')],
            StopReason::EndTurn,
            new Usage(1, 1),
            'm',
        ),
    );
    expect(undecorated(app(LlmClient::class)))->toBe(app(FakeLlmClient::class));

    // What Octane does after every request.
    app()->forgetScopedInstances();

    // The fake itself is asked, not the client of the container: that one writes a trace row, and this test has no transaction.
    $fresh = app(FakeLlmClient::class);
    expect($fresh->requests())->toBe([])
        ->and($fresh->chat(new LlmRequest('m', '', []))->content[0]->text)->toBe(FakeLlmClient::DEFAULT_ANSWER);
});

it('refuses the rule-based model in production, because it is a mock', function () {
    config(['llm.provider' => 'rule_based']);
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => app(LlmClient::class))->toThrow(LogicException::class, 'mock');
});

it('allows the rule-based model outside production', function (string $environment) {
    config(['llm.provider' => 'rule_based']);
    app()->detectEnvironment(fn () => $environment);

    expect(undecorated(app(LlmClient::class)))->toBeInstanceOf(RuleBasedLlmClient::class);
})->with(['local', 'testing', 'staging']);
