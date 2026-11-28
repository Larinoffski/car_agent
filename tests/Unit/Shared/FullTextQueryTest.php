<?php

use App\Shared\Search\FullTextQuery;

it('builds a websearch tsquery with the text search configuration and the text as bindings', function () {
    $query = new FullTextQuery('english', 'websearch');

    expect($query->sql())->toBe('websearch_to_tsquery(?::regconfig, ?)')
        ->and($query->bindings('heated seats'))->toBe(['english', 'heated seats']);
});

it('builds an OR tsquery for the or parser', function () {
    expect((new FullTextQuery('english', 'or'))->sql())->toContain("' | '");
});

it('refuses an unknown parser and names the options', function () {
    new FullTextQuery('english', 'plain');
})->throws(InvalidArgumentException::class, 'Unknown full-text parser [plain]; use one of: websearch, or.');
