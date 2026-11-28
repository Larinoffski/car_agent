<?php

namespace App\Shared\Http;

use Illuminate\Contracts\Validation\Validator;

/**
 * The text rule of every endpoint that takes free text: the search endpoints (query string) and the chat (body). For a FormRequest.
 */
trait RejectsUnsafeText
{
    /**
     * The same rule for fields of a request body (JSON): a text with a NUL byte or invalid UTF-8 is not valid text.
     *
     * @param  list<string>  $fields
     */
    private function rejectUnsafeBodyText(Validator $validator, array $fields): void
    {
        foreach ($fields as $field) {
            $value = $this->input($field);

            if (is_string($value) && (str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8'))) {
                $validator->errors()->add($field, "The $field field must be valid text.");
            }
        }
    }

    /**
     * PostgreSQL rejects a NUL byte and invalid UTF-8 in text. The raw query string is checked because
     * TrimStrings strips a NUL at the ends of a value before validation sees it.
     *
     * @param  list<string>  $fields
     */
    private function rejectUnsafeText(Validator $validator, array $fields): void
    {
        parse_str($this->getQueryString() ?? '', $raw);

        foreach ($fields as $field) {
            $value = $raw[$field] ?? null;

            if (is_string($value) && (str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8'))) {
                $validator->errors()->add($field, "The $field field must be valid text.");
            }
        }
    }
}
