<?php

namespace App\Modules\Knowledge\Http\Requests;

use App\Modules\Knowledge\Enums\DocumentTopic;
use App\Modules\Knowledge\Enums\RetrievalMode;
use App\Modules\Knowledge\Retrieval\Retriever;
use App\Shared\Http\RejectsUnsafeText;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class KnowledgeSearchRequest extends FormRequest
{
    use RejectsUnsafeText;

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'min:1', 'max:200'],
            'mode' => ['nullable', Rule::enum(RetrievalMode::class)],
            'limit' => ['nullable', 'integer', 'between:1,'.Retriever::MAX_LIMIT],
            'dealer_id' => ['nullable', 'integer', 'between:1,2147483647'],
            'topic' => ['nullable', Rule::enum(DocumentTopic::class)],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectUnsafeText($validator, ['q'])];
    }
}
