# 0042. Demo data is synthetic, deterministic and loaded by one command

## Status

Accepted

## Date

2026-11-27

## Context

Later stages measure search (indexes, full-text, vectors) and compare results between runs, so they need a large corpus of realistic listings that is the same every time and is not copied from a real marketplace.

## Decision

`php artisan listings:seed --count=20000 --dealers=200 --seed=1` (`make seed`) truncates leads, listings and dealers with identities restarted and inserts new rows in chunks. `App\Modules\Listings\Seeding\ListingGenerator` draws everything from `Random\Randomizer` over `Mt19937` seeded by `--seed` (no global random state, no clock), so the same options give identical rows. Makes and models come from a fixed catalogue; descriptions are composed from the listing's own attributes plus use-case, feature and condition phrases.

## Alternatives considered

- Faker: not reproducible across versions and gives unrelated words.
- A SQL dump in the repository: large, and cannot vary in size.
- A language model writing descriptions: costs money and is not deterministic.

## Consequences

The command destroys existing dealers, listings and leads (it needs `--force` outside local and testing). Changing the catalogue or the phrase lists changes the data for every seed value.
