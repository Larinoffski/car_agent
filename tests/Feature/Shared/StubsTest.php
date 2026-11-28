<?php

use App\Shared\DriverNotImplemented;
use App\Shared\Embedding\OpenAiEmbedder;
use App\Shared\Llm\AnthropicLlmClient;
use App\Shared\Llm\LlmRequest;
use App\Shared\Llm\OpenAiLlmClient;
use App\Shared\Search\ElasticsearchScoutEngine;
use App\Shared\VectorStore\ElasticsearchVectorStore;
use App\Shared\VectorStore\QdrantVectorStore;
use Laravel\Scout\Builder;

it('fails loudly naming the driver when a stub is used', function (Closure $call, string $driver) {
    expect($call)->toThrow(DriverNotImplemented::class, "[{$driver}]");
})->with([
    'elasticsearch vector upsert' => [fn () => (new ElasticsearchVectorStore)->upsert('c', 'k', [0.1]), 'elasticsearch'],
    'elasticsearch vector delete' => [fn () => (new ElasticsearchVectorStore)->delete('c', 'k'), 'elasticsearch'],
    'elasticsearch vector nearest' => [fn () => (new ElasticsearchVectorStore)->nearest('c', [0.1], 3), 'elasticsearch'],
    'qdrant vector upsert' => [fn () => (new QdrantVectorStore)->upsert('c', 'k', [0.1]), 'qdrant'],
    'qdrant vector delete' => [fn () => (new QdrantVectorStore)->delete('c', 'k'), 'qdrant'],
    'qdrant vector nearest' => [fn () => (new QdrantVectorStore)->nearest('c', [0.1], 3), 'qdrant'],
    'openai embed' => [fn () => (new OpenAiEmbedder)->embed(['a']), 'openai'],
    'openai dimensions' => [fn () => (new OpenAiEmbedder)->dimensions(), 'openai'],
    'openai model' => [fn () => (new OpenAiEmbedder)->model(), 'openai'],
    'anthropic chat' => [fn () => (new AnthropicLlmClient)->chat(new LlmRequest('m', '', [])), 'anthropic'],
    'openai chat' => [fn () => (new OpenAiLlmClient)->chat(new LlmRequest('m', '', [])), 'openai'],
    'elasticsearch scout update' => [fn () => (new ElasticsearchScoutEngine)->update(collect()), 'elasticsearch'],
    'elasticsearch scout search' => [fn () => (new ElasticsearchScoutEngine)->search(new Builder(new stdClass, 'q')), 'elasticsearch'],
]);
