<?php

namespace App\Shared\Llm;

enum Role: string
{
    case User = 'user';
    case Assistant = 'assistant';
}
