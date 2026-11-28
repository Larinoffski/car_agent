<?php

namespace App\Modules\Listings\Search;

/**
 * How the text of a query becomes a tsquery; the value is what config/search.php holds.
 */
enum FullTextParser: string
{
    /** websearch_to_tsquery: every term must match; quotes, "or" and "-" are syntax. */
    case Websearch = 'websearch';

    /** plainto_tsquery: every term must match; no syntax. */
    case Plain = 'plain';

    /** The terms of plainto_tsquery joined with OR; a listing with more of them ranks higher. */
    case Or = 'or';
}
