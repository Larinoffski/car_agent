<?php

namespace App\Modules\Knowledge\Retrieval;

use App\Modules\Knowledge\Enums\DocumentTopic;

/**
 * A question of the golden set. `dealerId` and `topic` are the filters the retrieval is given; the rule says which
 * chunks and documents count as relevant.
 */
final readonly class GoldenQuestion
{
    public function __construct(
        public string $id,
        public string $class,
        public string $question,
        public ?int $dealerId,
        public ?DocumentTopic $topic,
        public RelevanceRule $rule,
    ) {}
}
