<?php

namespace App\Modules\Listings\Http\Requests;

use App\Modules\Listings\Search\ListingSearchRules;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class ListingSearchRequest extends FormRequest
{
    use ValidatesListingFilters;

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ListingSearchRules::search();
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectUnsafeText($validator, ListingSearchRules::TEXT_FIELDS)];
    }
}
