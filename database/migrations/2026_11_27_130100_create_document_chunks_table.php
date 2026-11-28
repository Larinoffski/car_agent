<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The dimension is fixed in the column type, as for listings (ADR 0043): changing EMBEDDING_DIMENSIONS needs
        // a new migration that alters the column, rebuilds the index and re-embeds everything.
        Schema::create('document_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('dealer_documents')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->text('content');
            // Character (not byte) offsets into dealer_documents.body: substr(body, start_offset + 1, end_offset - start_offset) = content.
            $table->unsignedInteger('start_offset');
            $table->unsignedInteger('end_offset');
            $table->vector('embedding', config()->integer('embedding.dimensions'))->nullable();
            $table->string('embedding_model')->nullable();
            $table->char('embedding_hash', 64)->nullable();
            $table->timestamp('embedded_at')->nullable();

            // Also the index on document_id: it is the leading column.
            $table->unique(['document_id', 'position']);
        });

        DB::statement('ALTER TABLE document_chunks ADD CONSTRAINT document_chunks_offsets_check CHECK (start_offset >= 0 AND end_offset > start_offset)');

        // Generated like listings.search_vector (ADR 0046), over the content alone. The text search configuration is
        // written into the migration; config('search.fulltext.config') is what queries parse with and must name the
        // same one (a test compares it with this expression).
        DB::statement("ALTER TABLE document_chunks ADD COLUMN search_vector tsvector GENERATED ALWAYS AS (to_tsvector('english', coalesce(content, ''))) STORED");
        DB::statement('CREATE INDEX document_chunks_search_vector_gin ON document_chunks USING gin (search_vector)');

        $m = config()->integer('vector.pgvector.hnsw.m');
        $efConstruction = config()->integer('vector.pgvector.hnsw.ef_construction');

        DB::statement("CREATE INDEX document_chunks_embedding_hnsw ON document_chunks USING hnsw (embedding vector_cosine_ops) WITH (m = {$m}, ef_construction = {$efConstruction})");
    }

    public function down(): void
    {
        Schema::dropIfExists('document_chunks');
    }
};
