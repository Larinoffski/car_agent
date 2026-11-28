# 0035. Development containers run as the host user

## Status

Accepted

## Date

2026-11-27

## Context

The `dev` targets mount the checkout from the host (ADR 0018). The php-fpm workers run as `www-data` (uid 33), and `make composer`, `make artisan` and `make lint` run as root. On macOS Docker Desktop maps file ownership, so nothing shows. On Linux, including the GitHub runner (uid 1001), the workers cannot write `storage/` and `bootstrap/cache`, so an HTTP request fails with 500, and every command run through `make` leaves root-owned files in the checkout that the developer then cannot change or delete.

## Decision

- The Makefile exports `HOST_UID` and `HOST_GID` (`id -u`, `id -g`). The `app` service in `compose.local.yaml` and `compose.test.yaml`, and `horizon`, set `user: ${HOST_UID:?}:${HOST_GID:?}` (required, ADR 0025). Both runtimes and every `make` command (`composer`, `artisan`, `lint`, `test`) therefore run with the uid and gid of the user who owns the checkout.
- The `dev` targets of `docker/php/Dockerfile` make what an arbitrary uid needs usable: `COMPOSER_HOME=/tmp/composer` (the uid has no home directory), and for FrankenPHP `/data` and `/config` writable by anyone (Caddy keeps its state there). php-fpm needs nothing more: its pid and logs go to stderr, and it ignores the `user` and `group` directives when it does not start as root. The Octane state file lives in `storage/logs`, which is the host user's.
- `staging` and `production` are untouched: their images own their code (`www-data`).

## Alternatives considered

- `chown` or `chmod 777` on `storage/` and `bootstrap/cache` on the host before the run: fixes the workers only, leaves the root-owned files from `make composer`, and needs a step on every fresh clone.
- Build the image with the host uid as a build argument: ties the image to one user and needs a rebuild whenever the uid differs, for example between a laptop and CI.
- Keep root in the container and fix ownership after each command: easy to forget and races with a running worker.

## Consequences

On Linux the files written by the stack belong to the developer. On macOS nothing changes visibly. Run `make` for every compose call: `docker compose` called directly fails on the missing `HOST_UID`, as it already does without `APP_RUNTIME`. The Linux behaviour is proven by the `smoke` and `test` jobs of `.github/workflows/ci.yml` (uid 1001) and was not reproduced on the macOS development machine.
