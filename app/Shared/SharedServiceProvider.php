<?php

namespace App\Shared;

use App\Modules\Agent\Llm\RuleBasedLlmClient;
use App\Shared\Console\ReadinessCommand;
use App\Shared\Embedding\Embedder;
use App\Shared\Embedding\FakeEmbedder;
use App\Shared\Embedding\OpenAiEmbedder;
use App\Shared\Events\Console\DeclareTopologyCommand;
use App\Shared\Events\Console\PruneEventsCommand;
use App\Shared\Events\Console\ReplayDlqCommand;
use App\Shared\Events\EventBus;
use App\Shared\Events\LogEventBus;
use App\Shared\Events\RabbitMqConnection;
use App\Shared\Events\RabbitMqEventBus;
use App\Shared\Events\RabbitMqTopology;
use App\Shared\Llm\AnthropicLlmClient;
use App\Shared\Llm\Console\LlmUsageCommand;
use App\Shared\Llm\FakeLlmClient;
use App\Shared\Llm\LlmClient;
use App\Shared\Llm\LlmClock;
use App\Shared\Llm\LlmPricing;
use App\Shared\Llm\LlmRetrySettings;
use App\Shared\Llm\LlmTraceContext;
use App\Shared\Llm\OpenAiLlmClient;
use App\Shared\Llm\ResilientLlmClient;
use App\Shared\Llm\SystemLlmClock;
use App\Shared\Llm\TracingLlmClient;
use App\Shared\Outbox\Console\OutboxRelayCommand;
use App\Shared\Outbox\Console\RetryFailedOutboxCommand;
use App\Shared\Search\ElasticsearchScoutEngine;
use App\Shared\Translation\GlossaryTranslator;
use App\Shared\Translation\LlmTranslator;
use App\Shared\Translation\Translator;
use App\Shared\VectorStore\ElasticsearchVectorStore;
use App\Shared\VectorStore\PgvectorStore;
use App\Shared\VectorStore\QdrantVectorStore;
use App\Shared\VectorStore\VectorStore;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Laravel\Scout\EngineManager;
use LogicException;
use PhpAmqpLib\Channel\AMQPChannel;
use Psr\Log\LoggerInterface;

/**
 * Binds the swap points of ADR 0022 that Laravel has no driver system for.
 * The implementation is chosen by config at resolution time; the stubs fail when used.
 */
class SharedServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(VectorStore::class, fn (Application $app): VectorStore => match (self::setting('vector.store')) {
            'pgvector' => new PgvectorStore(
                $app->make('db'),
                self::collections(),
                config()->integer('vector.pgvector.ef_search'),
                config()->string('vector.pgvector.iterative_scan'),
            ),
            'elasticsearch' => new ElasticsearchVectorStore,
            'qdrant' => new QdrantVectorStore,
            default => self::unknown('VECTOR_STORE'),
        });

        $this->app->singleton(Embedder::class, fn (): Embedder => match (self::setting('embedding.provider')) {
            'fake' => new FakeEmbedder(config()->integer('embedding.dimensions')),
            'openai' => new OpenAiEmbedder,
            default => self::unknown('EMBEDDING_PROVIDER'),
        });

        // The glossary is read from its files once per worker; the translator holds no per-request state.
        $this->app->singleton(Translator::class, fn (): Translator => match (self::setting('translation.provider')) {
            'glossary' => GlossaryTranslator::fromFiles(self::glossaries()),
            'llm' => new LlmTranslator,
            default => self::unknown('TRANSLATION_PROVIDER'),
        });

        // The fake holds a scripted queue and the recorded requests: per-request state, so it is scoped.
        // Laravel (and Octane, after every request) flushes scoped instances; a singleton would leak the state
        // from one request into the next in a long-lived worker. The stubs hold no state.
        $this->app->scoped(FakeLlmClient::class);
        // The trace context is per request too: who asked, for which conversation, the attempt number (ADR 0064).
        $this->app->scoped(LlmTraceContext::class);
        // Every implementation is wrapped in the tracing decorator, so the fake and the stand-in are traced like a real
        // one, and the tracing one in the resilient decorator, so every retry is traced (ADR 0064, ADR 0065).
        $this->app->singleton(LlmClock::class, SystemLlmClock::class);
        $this->app->scoped(LlmClient::class, fn (Application $app): LlmClient => new ResilientLlmClient(
            new TracingLlmClient(
                match (self::setting('llm.provider')) {
                    'fake' => $app->make(FakeLlmClient::class),
                    // A mock for trying the chat by hand without a provider key; see its class and ADR 0059.
                    'rule_based' => $app->environment('production')
                        ? throw new LogicException('LLM_PROVIDER=rule_based is a mock and must not run in production; choose a real provider.')
                        : new RuleBasedLlmClient,
                    'anthropic' => new AnthropicLlmClient,
                    'openai' => new OpenAiLlmClient,
                    default => self::unknown('LLM_PROVIDER'),
                },
                new LlmPricing(self::prices()),
                $app->make(LlmTraceContext::class),
                $app->make(LoggerInterface::class),
                self::setting('llm.provider'),
            ),
            $app->make(LlmClock::class),
            $app->make(LlmTraceContext::class),
            LlmRetrySettings::fromConfig(),
        ));

        // Scoped: the RabbitMQ bus holds an open connection, which must not outlive a request in a worker.
        $this->app->scoped(EventBus::class, fn (Application $app): EventBus => match (self::setting('eventbus.driver')) {
            'log' => new LogEventBus($app->make(LoggerInterface::class)),
            'rabbitmq' => new RabbitMqEventBus(fn (): AMQPChannel => $app->make(RabbitMqConnection::class)->channel(), config()->string('eventbus.rabbitmq.exchange'), (float) config()->integer('eventbus.rabbitmq.confirm_timeout')),
            default => self::unknown('EVENT_BUS_DRIVER'),
        });

        // The names and the retry delay come from config on every resolution; the class holds no state.
        $this->app->bind(RabbitMqTopology::class, fn (): RabbitMqTopology => new RabbitMqTopology(
            config()->string('eventbus.rabbitmq.exchange'),
            config()->string('eventbus.rabbitmq.consumer.queue'),
            config()->string('eventbus.rabbitmq.consumer.binding_key'),
            config()->integer('eventbus.rabbitmq.consumer.retry_delay_seconds'),
        ));
    }

    public function boot(): void
    {
        $this->commands([ReadinessCommand::class, LlmUsageCommand::class, OutboxRelayCommand::class, RetryFailedOutboxCommand::class, DeclareTopologyCommand::class, ReplayDlqCommand::class, PruneEventsCommand::class]);

        $this->callAfterResolving(EngineManager::class, function (EngineManager $manager): void {
            $manager->extend('elasticsearch', fn (): ElasticsearchScoutEngine => new ElasticsearchScoutEngine);
        });
    }

    private static function setting(string $key): string
    {
        return config()->string($key);
    }

    private static function unknown(string $variable): never
    {
        throw new InvalidArgumentException("Unknown value of {$variable}; see ADR 0022 for the options.");
    }

    /**
     * @return array<string, array{input: int, output: int}>
     */
    private static function prices(): array
    {
        /** @var array<string, array{input: int, output: int}> */
        return config('llm.prices');
    }

    /**
     * @return array<string, array{table: string, key: string, column: string}>
     */
    private static function collections(): array
    {
        /** @var array<string, array{table: string, key: string, column: string}> */
        return config('vector.collections');
    }

    /**
     * @return array<string, string>
     */
    private static function glossaries(): array
    {
        /** @var array<string, string> */
        return config('translation.glossaries');
    }
}
