<?php

namespace App\Modules\Knowledge\Console;

use App\Modules\Knowledge\Seeding\DocumentGenerator;
use App\Modules\Knowledge\Seeding\DocumentSeeder;
use Illuminate\Console\Command;
use InvalidArgumentException;

class SeedDocumentsCommand extends Command
{
    protected $signature = 'knowledge:seed
        {--dealers=12 : Number of dealers that get documents, from the dealers that exist}
        {--seed=1 : The same seed gives the same documents}
        {--force : Run outside local and testing}';

    protected $description = 'Delete all dealer documents and their chunks and replace them with deterministic synthetic documents';

    public function handle(DocumentSeeder $seeder): int
    {
        $dealers = filter_var($this->option('dealers'), FILTER_VALIDATE_INT);
        $seed = filter_var($this->option('seed'), FILTER_VALIDATE_INT);

        if ($dealers === false || $dealers < 1 || $dealers > DocumentGenerator::MAX_DEALERS || $seed === false) {
            $this->error('--dealers must be an integer between 1 and '.DocumentGenerator::MAX_DEALERS.' and --seed an integer.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->laravel->environment(['local', 'testing'])) {
            $this->error('This deletes all dealer documents and their chunks; outside local and testing it needs --force.');

            return self::FAILURE;
        }

        $started = microtime(true);

        try {
            $documents = $seeder->seed($dealers, $seed);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('Seeded %d documents for %d dealers in %.1f s.', $documents, $dealers, microtime(true) - $started));

        return self::SUCCESS;
    }
}
