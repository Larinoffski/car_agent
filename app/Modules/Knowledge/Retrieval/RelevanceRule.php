<?php

namespace App\Modules\Knowledge\Retrieval;

use App\Modules\Knowledge\Enums\DocumentTopic;

/**
 * What makes a chunk relevant to a golden question, evaluated by the database: it belongs to a document of the
 * dealer and the topic (each only when given) and its text contains every one of the strings, compared case
 * insensitively. A document is relevant when it matches the dealer and the topic and its body contains every
 * string.
 */
final readonly class RelevanceRule
{
    /** @param  non-empty-list<string>  $contains */
    public function __construct(
        public ?int $dealerId,
        public ?DocumentTopic $topic,
        public array $contains,
    ) {}
}
