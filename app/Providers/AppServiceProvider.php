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
        RateLimiter::for('listing-search', fn (Request $request): Limit => Limit::perMinute(config()->integer('vector.search.rate_limit_per_minute'))->by((string) $request->ip()));
    }
}
