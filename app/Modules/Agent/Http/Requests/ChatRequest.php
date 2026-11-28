<?php

namespace App\Modules\Agent\Http\Requests;

use App\Shared\Http\RejectsUnsafeText;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class ChatRequest extends FormRequest
{
    use RejectsUnsafeText;

    /**
     * `conversation_id` is not checked for being a UUID: one that names no conversation, malformed or not, is a 404
     * like an unknown one, and says nothing about which it is.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'message' => ['required', 'string', 'min:1', 'max:2000'],
            'conversation_id' => ['nullable', 'string', 'max:100'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectUnsafeBodyText($validator, ['message'])];
    }
}
