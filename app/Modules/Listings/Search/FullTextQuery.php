<?php

namespace App\Modules\Listings\Search;

use App\Shared\Search\FullTextQuery as SharedFullTextQuery;

/**
 * The tsquery builder of a listing search: the shared FullTextQuery, kept under its name so the listing search
 * classes keep their constructor types.
 */
final readonly class FullTextQuery extends SharedFullTextQuery {}
