<?php

namespace App\Modules\Listings\Search;

use App\Modules\Listings\Enums\SearchMode;
use App\Shared\Translation\Language;
use InvalidArgumentException;

/**
 * The one entry point for searching listings by text: picks the implementation for the mode. The HTTP endpoint,
 * the retrieval evaluation and later the agent tools all call it.
 */
final class ListingSearch
{
    /** The most hits one search returns; more is refused, not silently cut. */
    public const int MAX_LIMIT = 50;

    public function __construct(
        private readonly ListingFullTextSearch $fullText,
        private readonly ListingVectorSearch $vector,
        private readonly ListingHybridSearch $hybrid,
        private readonly ListingTranslationSearch $translated,
    ) {}

    /**
     * @param  array<string, string|int>  $filters  Column => value, see ListingSearchFilters.
     * @param  Language  $language  The language of the query: English searches the listings, any other the translations of that language (ADR 0061).
     * @return list<ListingSearchHit> Scores mean different things per mode and are comparable within one result only.
     */
    public function search(SearchMode $mode, string $query, int $limit, array $filters = [], Language $language = Language::En): array
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('The limit must be between 1 and '.self::MAX_LIMIT.", got {$limit}.");
        }

        if (! $language->isSource()) {
            return $this->translated->search($language, $mode, $query, $limit, $filters);
        }

        return match ($mode) {
            SearchMode::Fulltext => $this->fullText->search($query, $limit, $filters),
            SearchMode::Vector => $this->vector->search($query, $limit, $filters),
            SearchMode::Hybrid => $this->hybrid->search($query, $limit, $filters),
        };
    }
}
