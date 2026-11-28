<?php

namespace App\Modules\Listings\Console;

use App\Modules\Listings\Seeding\ListingSeeder;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;

class SeedListingsCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'listings:seed
        {--count=20000 : Number of listings}
        {--dealers=200 : Number of dealers}
        {--seed=1 : The same seed gives the same data}
        {--chunk=1000 : Rows per insert statement}
        {--force : Run in production}';

    protected $description = 'Replace dealers, listings and leads with deterministic synthetic data';

    public function handle(ListingSeeder $seeder): int
    {
        $count = $this->intOption('count');
        $dealers = $this->intOption('dealers');
        $chunk = $this->intOption('chunk');

        if ($count < 1 || $dealers < 1 || $chunk < 1) {
            $this->error('--count, --dealers and --chunk must be integers of at least 1.');

            return self::FAILURE;
        }

        if (! $this->confirmToProceed()) {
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
