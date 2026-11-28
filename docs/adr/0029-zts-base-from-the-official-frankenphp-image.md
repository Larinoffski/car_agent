# 0029. ZTS base from the official FrankenPHP image

## Status

Accepted

## Date

2026-11-27

## Context

ADR 0018 requires a ZTS base for FrankenPHP next to the NTS base. FrankenPHP is a Go binary (Caddy) that embeds PHP, so the base cannot simply be the official `php:*-zts` image; it needs a PHP built for embedding.

## Decision

- The `base-zts` stage in `docker/php/Dockerfile` builds on the official `dunglas/frankenphp` image, tag `${FRANKENPHP_VERSION}-php${PHP_VERSION}-trixie`: Debian trixie like the NTS base, PHP version from the same `PHP_VERSION` argument (ADR 0004).
- `FRANKENPHP_VERSION` is a Dockerfile `ARG`, set in one place and pinned to a minor version; upgrade by changing it, rebuilding and running the tests.
- Extensions are added with `install-php-extensions`, the helper shipped in that image: `bcmath intl pcntl pdo_pgsql zip`. `opcache` is already built in. Xdebug in `frankenphp-dev` comes from the same helper, at the version pinned for the NTS base.
- `frankenphp-prod` runs as `www-data`, not as root: `public`, `storage`, `bootstrap/cache` and the Caddy data and config directories are owned by it.

## Alternatives considered

- Compile PHP with ZTS and add the FrankenPHP binary by hand: full control, but a long build and a maintenance burden for no gain.
- Download the FrankenPHP binary on `octane:start`: Octane can do it, but the image would depend on the network at start and the binary would not be pinned.
- A separate Dockerfile for FrankenPHP: contradicts ADR 0018.

## Consequences

The ZTS base is a third-party image, tracked by version; its Debian and PHP patch levels follow the image maintainers. The two bases install extensions differently (`docker-php-ext-install` and `install-php-extensions`).
