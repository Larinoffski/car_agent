<?php

namespace App\Modules\Listings\Search;

use App\Modules\Listings\Enums\SearchMode;
use App\Shared\Search\PostgresRankedSearch;
use App\Shared\Search\SearchSource;
use App\Shared\Translation\Language;
use Closure;
use InvalidArgumentException;

/**
 * Search in a language other than English (ADR 0061): the three modes over the translation rows of that language,
 * through the same PostgresRankedSearch as the English search (one copy of the fusion SQL), with the translation
 * table as the source and the listings joined for the filters and the rule that only active listings are searched.
 * The full-text configuration is the language's own (`french`, `spanish`), the vector list reads the embeddings of
 * the translations. A listing without a translation in the language is not in the index and is never returned.
 * The hit's listing is the English original and its translation is the row that matched.
 */
final class ListingTranslationSearch
{
    /**
     * @param  Closure(Language): PostgresRankedSearch  $ranked  The ranked search whose full-text query uses the configuration of the language.
     */
    public function __construct(
        private readonly Closure $ranked,
        private readonly ListingTranslationHitLoader $hits,
    ) {}

    /**
     * @param  array<string, string|int>  $filters  Column => value, see ListingSearchFilters.
     * @return list<ListingSearchHit> Scored as the English search of the same mode scores.
     */
    public function search(Language $language, SearchMode $mode, string $query, int $limit, array $filters = []): array
    {
        if ($language->isSource()) {
            throw new InvalidArgumentException("{$language->label()} is the language of the listings; it has no translations to search.");
        }

        [$where, $bindings] = ListingSearchFilters::sql([...ListingSearchFilters::forActiveListings($filters, 'l'), 't.language' => $language->value]);
        $source = new SearchSource('listing_translations', 'id', 'search_vector', 'listing_translations', 'JOIN listings AS l ON l.id = t.listing_id');
        $ranked = ($this->ranked)($language);

        return $this->hits->load(match ($mode) {
            SearchMode::Fulltext => $ranked->fullText($source, $query, $limit, $where, $bindings),
            SearchMode::Vector => $ranked->vector($source, $query, $limit, $where, $bindings),
            SearchMode::Hybrid => $ranked->hybrid($source, $query, $limit, $where, $bindings),
        });
    }
}
