<?php

namespace App\Modules\Listings\Search;

use InvalidArgumentException;

/**
 * The SQL that turns the text of a query into a tsquery, for the parser chosen in config/search.php. Query text
 * only ever travels as a binding to one of PostgreSQL's own parsers, which never raise a syntax error;
 * nothing is concatenated into the query.
 */
final readonly class FullTextQuery
{
    private FullTextParser $parser;

    public function __construct(private string $config, string $parser)
    {
        $this->parser = FullTextParser::tryFrom($parser)
            ?? throw new InvalidArgumentException("Unknown full-text parser [{$parser}]; use one of: ".implode(', ', array_column(FullTextParser::cases(), 'value')).'.');
    }

    /** An expression with two placeholders; the bindings are given by bindings(). */
    public function sql(): string
    {
        return match ($this->parser) {
            FullTextParser::Websearch => 'websearch_to_tsquery(?::regconfig, ?)',
            FullTextParser::Plain => 'plainto_tsquery(?::regconfig, ?)',
            // plainto_tsquery joins the terms with &; the text form is safe to rewrite, and stop words are
            // already gone from it.
            FullTextParser::Or => "replace(plainto_tsquery(?::regconfig, ?)::text, ' & ', ' | ')::tsquery",
        };
    }

    /** @return list<string> */
    public function bindings(string $text): array
    {
        return [$this->config, $text];
    }
}
