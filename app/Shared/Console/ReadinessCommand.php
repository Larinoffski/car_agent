<?php

namespace App\Shared\Console;

use App\Shared\Embedding\Embedder;
use App\Shared\Events\EventBus;
use App\Shared\Llm\LlmClient;
use App\Shared\Translation\Translator;
use App\Shared\VectorStore\VectorStore;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What a deploy must know before it sends traffic and that `GET /up` does not say: `/up` is 200 once the framework
 * boots, with the database down, a migration missing, the vector extension absent or a driver name misspelled. The
 * exit code is 0 only when none of those holds. It reads and resolves; it writes nothing and calls no provider.
 */
class ReadinessCommand extends Command
{
    protected $signature = 'app:ready';

    protected $description = 'Check the database, the pending migrations, the vector extension and the configured drivers';

    public function handle(Migrator $migrator): int
    {
        $problems = [];

        try {
            DB::select('select 1');
            $problems = [...$problems, ...$this->databaseProblems($migrator)];
        } catch (Throwable $e) {
            $problems[] = 'The database is unreachable: '.$e::class;
        }

        foreach ([VectorStore::class, Embedder::class, Translator::class, LlmClient::class, EventBus::class] as $contract) {
            try {
                app($contract);
            } catch (Throwable $e) {
                $problems[] = "{$contract} does not resolve: ".$e->getMessage();
            }
        }

        foreach ($problems as $problem) {
            $this->error($problem);
        }
        if ($problems === []) {
            $this->info('Ready.');
        }

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @return list<string> */
    private function databaseProblems(Migrator $migrator): array
    {
        $problems = [];

        if (DB::selectOne("select 1 as present from pg_extension where extname = 'vector'") === null) {
            $problems[] = 'The vector extension is not installed in this database.';
        }

        $repository = $migrator->getRepository();
        $ran = $repository->repositoryExists() ? $repository->getRan() : [];
        $files = array_keys($migrator->getMigrationFiles([...$migrator->paths(), database_path('migrations')]));
        $pending = count(array_diff($files, $ran));
        if ($pending > 0) {
            $problems[] = "There are {$pending} pending migration(s); run `php artisan migrate --force`.";
        }

        return $problems;
    }
}
