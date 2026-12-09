# 0036. Domain code lives in modules under app/Modules

## Status

Accepted

## Date

2026-11-27

## Context

The domain (listings, leads, and later search and the agent) needs a home. Laravel's default puts every model in `app/Models` and every controller in `app/Http`, which mixes unrelated parts of the domain as it grows.

## Decision

- Each bounded part of the domain is a directory `app/Modules/<Module>` (namespace `App\Modules\<Module>`) holding its models, enums, HTTP layer (controllers, form requests, resources), console commands and a service provider when it needs one.
- Migrations and factories stay in `database/migrations` and `database/factories`: Laravel and PHPStan look there, and migration order is global. Models name their factory in `newFactory()`.
- Routes stay in `routes/api.php`; modules do not register their own route files until one needs it.
- `app/Shared` stays for the swap-point contracts of ADR 0022; `App\Models\User` is untouched.
- A module may refer to another module's model (a lead belongs to a listing); it does not reach into its HTTP layer.

## Alternatives considered

- Laravel's default layout: nothing to set up, but `app/Models` becomes a flat list of every table.
- Separate Composer packages per module: real isolation, but build and release overhead for a single-team MVP.

## Consequences

Related code sits together and a module can be read on its own. Factories live away from their models, so a model needs `newFactory()` and PHPStan generics (`@use HasFactory<...>`).
