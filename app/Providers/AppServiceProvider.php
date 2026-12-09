<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Stateless: the closure reads config and the request on every call, so nothing sticks to an Octane worker.
        // The counters live in the cache store (the database by default).
        // Both search endpoints run the embedder and an index scan per call, so they share the allowance but not the
        // counter: a client that has used up one can still call the other. POST /graphql uses `listing-search` too, so
        // a client address has one allowance for listing search, whichever API it calls (ADR 0060).
        RateLimiter::for('listing-search', fn (Request $request): Limit => Limit::perMinute(config()->integer('vector.search.rate_limit_per_minute'))->by((string) $request->ip()));
        // The chat runs the model, up to several calls per request, so it has a stricter allowance of its own.
        RateLimiter::for('chat', fn (Request $request): Limit => Limit::perMinute(config()->integer('agent.chat.rate_limit_per_minute'))->by((string) $request->ip()));
        // Reading a conversation and the user's confirm and decline cost no model call, so the allowance is larger.
        RateLimiter::for('chat-actions', fn (Request $request): Limit => Limit::perMinute(config()->integer('agent.chat.actions_rate_limit_per_minute'))->by((string) $request->ip()));
        RateLimiter::for('knowledge-search', fn (Request $request): Limit => Limit::perMinute(config()->integer('vector.search.rate_limit_per_minute'))->by((string) $request->ip()));
    }
}
