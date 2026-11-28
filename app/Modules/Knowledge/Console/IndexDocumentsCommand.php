<?php

namespace App\Modules\Knowledge\Console;

use App\Modules\Knowledge\Indexing\DocumentIndexer;
use Illuminate\Console\Command;

class IndexDocumentsCommand extends Command
{
    protected $signature = 'knowledge:index
        {--all : Cut and embed every document again, whatever the hashes say}';

    protected $description = 'Chunk dealer documents and embed the chunks; documents and chunks that are current are skipped unless --all is given';

    public function handle(DocumentIndexer $indexer): int
    {
        $started = microtime(true);
        $result = $indexer->indexAll((bool) $this->option('all'));
        $documents = $result->documentsChunked + $result->documentsRefreshed + $result->documentsUnchanged + $result->documentsSkipped;

        $this->info(sprintf(
            'Documents: chunked %d, refreshed %d, unchanged %d, skipped %d.',
            $result->documentsChunked, $result->documentsRefreshed, $result->documentsUnchanged, $result->documentsSkipped,
        ));
        $this->info(sprintf(
            'Chunks: embedded %d, reused %d, unchanged %d, empty %d. %d documents in %.1f s.',
            $result->chunksEmbedded, $result->chunksReused, $result->chunksUnchanged, $result->chunksEmpty,
            $documents, microtime(true) - $started,
        ));

        if ($result->documentsSkipped > 0) {
            $this->warn('Skipped documents were locked by another worker, deleted or edited during the run. Run the command again to index them.');
        }

        return self::SUCCESS;
    }
}
