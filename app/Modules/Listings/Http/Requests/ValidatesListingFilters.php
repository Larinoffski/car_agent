<?php

namespace App\Modules\Listings\Http\Requests;

use App\Modules\Listings\Enums\BodyType;
use App\Modules\Listings\Enums\FuelType;
use App\Modules\Listings\Enums\Transmission;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

/**
 * The equality filters and the text rule that GET /api/v1/listings and GET /api/v1/listings/search share.
 * For a FormRequest.
 */
trait ValidatesListingFilters
{
    /** @return array<string, list<mixed>> */
    private function filterRules(): array
    {
        return [
            'make' => ['nullable', 'string', 'max:64'],
            'model' => ['nullable', 'string', 'max:64'],
            'body_type' => ['nullable', Rule::enum(BodyType::class)],
            'transmission' => ['nullable', Rule::enum(Transmission::class)],
            'fuel_type' => ['nullable', Rule::enum(FuelType::class)],
            'dealer_id' => ['nullable', 'integer', 'between:1,2147483647'],
        ];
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
