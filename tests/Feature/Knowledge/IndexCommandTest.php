<?php

use App\Modules\Knowledge\Models\DealerDocument;
use App\Modules\Knowledge\Models\DocumentChunk;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

// knowledgeEmbedder(), chunkingOf() and sentencesDocument() come from IndexDocumentsTest.php.

it('indexes the documents and prints the counts', function () {
    knowledgeEmbedder();
    chunkingOf(200, 40);
    sentencesDocument(12);
    sentencesDocument(8);

    $this->artisan('knowledge:index')
        ->expectsOutputToContain('Documents: chunked 2, refreshed 0, unchanged 0, skipped 0.')
        ->expectsOutputToContain('Chunks: embedded')
        ->assertSuccessful();

    expect(DocumentChunk::query()->count())->toBeGreaterThan(2)
        ->and(DB::table('document_chunks')->whereNull('embedding')->count())->toBe(0);
});

it('does nothing on a second run and says so', function () {
    $spy = knowledgeEmbedder();
    chunkingOf(200, 40);
    sentencesDocument(12);
    $this->artisan('knowledge:index')->assertSuccessful();
    $spy->calls = [];

    $this->artisan('knowledge:index')
        ->expectsOutputToContain('Documents: chunked 0, refreshed 0, unchanged 1, skipped 0.')
        ->expectsOutputToContain('Chunks: embedded 0, reused 0')
        ->assertSuccessful();

    expect($spy->calls)->toBe([]);
});

it('re-chunks and re-embeds everything with --all', function () {
    $spy = knowledgeEmbedder();
    chunkingOf(200, 40);
    sentencesDocument(12);
    $this->artisan('knowledge:index')->assertSuccessful();
    $spy->calls = [];

    $this->artisan('knowledge:index', ['--all' => true])
        ->expectsOutputToContain('Documents: chunked 1, refreshed 0, unchanged 0, skipped 0.')
        ->assertSuccessful();

    expect($spy->embeddedTexts())->toBe(DocumentChunk::query()->count());
});

it('says when a run skipped a document and how to pick it up', function () {
    $spy = knowledgeEmbedder();
    chunkingOf(200, 40);
    $document = sentencesDocument(12);
    $spy->duringEmbed = fn () => DealerDocument::query()->whereKey($document->id)->update(['body' => 'Edited meanwhile.']);

    $this->artisan('knowledge:index')
        ->expectsOutputToContain('skipped 1')
        ->expectsOutputToContain('Run the command again')
        ->assertSuccessful();
});

it('lists the new commands among the registered ones', function () {
    expect(array_keys(Artisan::all()))->toContain('knowledge:index', 'knowledge:seed');
});
