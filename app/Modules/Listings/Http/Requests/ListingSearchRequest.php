<?php

namespace App\Modules\Listings\Http\Requests;

use App\Modules\Listings\Enums\SearchMode;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListingSearchRequest extends FormRequest
{
    use ValidatesListingFilters;

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'min:1', 'max:200'],
            'mode' => ['nullable', Rule::enum(SearchMode::class)],
            'limit' => ['nullable', 'integer', 'between:1,50'],
            ...$this->filterRules(),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectUnsafeText($validator, ['q', 'make', 'model'])];
    }
}
