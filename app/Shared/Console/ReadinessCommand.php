<?php

namespace App\Shared\Console;

use App\Shared\Embedding\Embedder;
use App\Shared\Events\EventBus;
use App\Shared\Llm\DecoratesLlmClient;
use App\Shared\Llm\LlmClient;
use App\Shared\StandIn;
use App\Shared\Translation\Translator;
use App\Shared\VectorStore\VectorStore;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What a deploy must know before it sends traffic and that `GET /up` does not say: `/up` is 200 once the framework
 * boots, with the database down, a migration missing, the vector extension absent or a driver name misspelled. The
 * exit code is 0 only when none of those holds. It prints the implementation bound to each swap point, and in staging
 * and production a bound stand-in (App\Shared\StandIn) is a problem unless `--allow-stand-ins` is given. It reads and resolves; it writes nothing and calls no provider.
 */
class ReadinessCommand extends Command
{
    protected $signature = 'app:ready {--allow-stand-ins : Do not fail in staging or production while a stand-in (fake, mock, hashing, glossary, log bus) is bound}';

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

        $strict = app()->environment('staging', 'production') && ! $this->option('allow-stand-ins');
        foreach ([VectorStore::class, Embedder::class, Translator::class, LlmClient::class, EventBus::class] as $contract) {
            try {
                $implementation = $this->implementation(app($contract));
            } catch (Throwable $e) {
                // The class only: the message of a configuration or connection error can hold a value.
                $problems[] = "{$contract} does not resolve: ".$e::class;

                continue;
            }
            if (! $implementation instanceof StandIn) {
                $this->line("{$contract}: ".$implementation::class);

                continue;
            }
            if ($strict) {
                $problems[] = "{$contract} is a stand-in: ".$implementation::class.'; a real implementation is required in '.app()->environment().' (or pass --allow-stand-ins).';
            } else {
                $this->warn("{$contract}: ".$implementation::class.' (stand-in)');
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

    /** The model client behind its tracing and retry decorators; any other swap point as it is. */
    private function implementation(object $resolved): object
    {
        while ($resolved instanceof DecoratesLlmClient) {
            $resolved = $resolved->inner();
        }

        return $resolved;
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
