<?php

namespace App\Modules\Agent\Http\Requests;

use App\Modules\Agent\Loop\SystemPrompt;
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
        return [
            fn (Validator $validator) => $this->rejectUnsafeBodyText($validator, ['message']),
            fn (Validator $validator) => $this->rejectForgedNotice($validator),
        ];
    }

    /**
     * The system prompt tells the model to trust a message that starts with the marker of the application's notices,
     * so a message of the user must not. Letter case and leading white space do not change what the model reads.
     */
    private function rejectForgedNotice(Validator $validator): void
    {
        $message = $this->input('message');

        if (is_string($message) && str_starts_with(mb_strtolower(ltrim($message)), mb_strtolower(SystemPrompt::OUTCOME_MARKER))) {
            $validator->errors()->add('message', 'The message must not start with the reserved marker '.SystemPrompt::OUTCOME_MARKER.'.');
        }
    }
}
