<?php

namespace App\Modules\Agent\Tools;

use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Knowledge\Retrieval\Passage;
use App\Modules\Knowledge\Retrieval\Retriever;

/**
 * Retrieval over dealer documents (Retriever, hybrid): passages with the citation that locates each of them. The
 * retriever has no relevance threshold, so a non-empty result does not mean the documents answer the question; the
 * description says so, and the model is told to judge the text.
 */
final readonly class SearchDocsTool implements Tool
{
    public const int DEFAULT_LIMIT = 3;

    public const int MAX_LIMIT = 5;

    public function __construct(private Retriever $retriever, private ToolOutput $output) {}

    public function name(): string
    {
        return 'search_docs';
    }

    public function description(): string
    {
        return 'Search the dealers\' policy documents (warranty, trade-in, financing, service, returns) for a question. '
            .'Returns up to '.self::MAX_LIMIT.' passages, best first, each with its citation (document id, title, dealer, '
            .'topic, chunk position, offsets, content hash). The nearest passages are always returned, however far: '
            .'read them and answer only what they say; if they do not answer the question, say that you do not know. '
            .'Optionally narrow the search to one dealer or one topic.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'question' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'description' => 'The question to find passages for, in plain words.'],
                'dealer_id' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 2147483647, 'description' => 'Only documents of this dealer.'],
                'topic' => ['type' => 'string', 'enum' => array_column(DocumentTopic::cases(), 'value'), 'description' => 'Only documents about this topic.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'description' => 'How many passages to return, default '.self::DEFAULT_LIMIT.'.'],
            ],
            'required' => ['question'],
            'additionalProperties' => false,
        ];
    }

    public function execute(array $input): ToolResult
    {
        $passages = $this->retriever->retrieve(
            is_string($input['question'] ?? null) ? $input['question'] : '',
            is_int($input['limit'] ?? null) ? $input['limit'] : self::DEFAULT_LIMIT,
            is_int($input['dealer_id'] ?? null) ? $input['dealer_id'] : null,
            is_string($input['topic'] ?? null) ? DocumentTopic::tryFrom($input['topic']) : null,
        );

        $encoded = $this->output->encode(['passages' => array_map($this->passage(...), $passages)], 'passages');

        return ToolResult::ok($encoded->json, [], array_map(
            static fn (Passage $passage) => $passage->citation,
            array_slice($passages, 0, $encoded->kept),
        ));
    }

    /** @return array<string, mixed> */
    private function passage(Passage $passage): array
    {
        $citation = $passage->citation;

        return [
            'text' => $this->output->text($passage->text),
            'score' => round($passage->score, 6),
            'citation' => [
                'document_id' => $citation->documentId,
                'document_title' => $this->output->text($citation->documentTitle),
                'dealer_id' => $citation->dealerId,
                'topic' => $citation->topic->value,
                'chunk_position' => $citation->chunkPosition,
                'start_offset' => $citation->startOffset,
                'end_offset' => $citation->endOffset,
                'content_hash' => $citation->contentHash,
            ],
        ];
    }
}
