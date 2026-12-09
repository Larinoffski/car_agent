<?php

namespace App\Shared\Llm;

final readonly class Usage
{
    public function __construct(
        public int $inputTokens,
        public int $outputTokens,
    ) {}
}
