<?php

namespace App\Modules\Agent\Answer;

use App\Shared\Llm\ToolDefinition;

/**
 * How the model gives the structured answer: it calls the terminal tool `final_answer` (ADR 0055). The tool is not
 * one of the registry's: the loop handles it itself, it is always offered, and calling it ends the run.
 */
final class FinalAnswerSchema
{
    public const string TOOL_NAME = 'final_answer';

    public const int MAX_ANSWER_CHARS = 4000;

    public const int MAX_LISTING_IDS = 10;

    public const int MAX_CITATIONS = 5;

    public const int MAX_FOLLOW_UPS = 3;

    public static function definition(): ToolDefinition
    {
        return new ToolDefinition(
            self::TOOL_NAME,
            'Give the user your final answer. Call it exactly once, when you are done; it ends the conversation turn. '
            .'Put the text for the user in `answer`. List in `listing_ids` the listings you recommend or refer to, and in '
            .'`citations` the document passages your answer relies on (document_id and chunk_position as search_docs '
            .'returned them). Use only ids and passages that tools returned in this conversation: others are removed. '
            .'Put questions you need the user to answer in `follow_up_questions`.',
            self::schema(),
        );
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'answer' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_ANSWER_CHARS, 'description' => 'The answer for the user, in the language of the user.'],
                'listing_ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'maxItems' => self::MAX_LISTING_IDS],
                'citations' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'document_id' => ['type' => 'integer', 'minimum' => 1],
                            'chunk_position' => ['type' => 'integer', 'minimum' => 0],
                        ],
                        'required' => ['document_id', 'chunk_position'],
                        'additionalProperties' => false,
                    ],
                    'maxItems' => self::MAX_CITATIONS,
                ],
                'follow_up_questions' => ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 300], 'maxItems' => self::MAX_FOLLOW_UPS],
            ],
            'required' => ['answer'],
            'additionalProperties' => false,
        ];
    }
}
