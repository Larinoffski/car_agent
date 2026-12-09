<?php

namespace App\Modules\Listings\Search;

use App\Shared\Embedding\QueryVector;

/**
 * The query vector of a listing search: the shared QueryVector, kept under its name so the listing search
 * classes keep their constructor types.
 */
final class ListingQueryVector extends QueryVector {}
