<?php

namespace App\Modules\Listings\Console;

use App\Modules\Listings\Seeding\ListingSeeder;
use Illuminate\Console\Command;

class SeedListingsCommand extends Command
{
    // PostgreSQL allows 65535 bind parameters per statement; a listing row binds 14, so 4000 rows stay below it.
    private const int MAX_CHUNK = 4000;

    protected $signature = 'listings:seed
        {--count=20000 : Number of listings}
        {--dealers=200 : Number of dealers}
        {--seed=1 : The same seed gives the same data}
        {--chunk=1000 : Rows per insert statement}
        {--force : Run outside local and testing}';

    protected $description = 'Delete leads, listings and dealers (and with them dealer documents and their chunks) and replace them with deterministic synthetic data';

    public function handle(ListingSeeder $seeder): int
    {
        $count = $this->intOption('count');
        $dealers = $this->intOption('dealers');
        $chunk = $this->intOption('chunk');

        if ($count < 1 || $dealers < 1) {
            $this->error('--count and --dealers must be integers of at least 1.');

            return self::FAILURE;
        }

        if ($chunk < 1 || $chunk > self::MAX_CHUNK) {
            $this->error('--chunk must be between 1 and '.self::MAX_CHUNK.'.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->laravel->environment(['local', 'testing'])) {
            $this->error('This deletes all leads, listings, dealers and dealer documents; outside local and testing it needs --force.');

            return self::FAILURE;
        }

        $started = microtime(true);
        $seeder->seed($count, $dealers, $this->intOption('seed'), $chunk);
        $this->info(sprintf('Seeded %d dealers and %d listings in %.1f s.', $dealers, $count, microtime(true) - $started));

        return self::SUCCESS;
    }

    private function intOption(string $name): int
    {
        $value = filter_var($this->option($name), FILTER_VALIDATE_INT);

        return $value === false ? 0 : $value;
    }
}
