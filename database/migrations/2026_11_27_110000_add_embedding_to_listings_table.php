<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The dimension is fixed in the column type: changing EMBEDDING_DIMENSIONS needs a new migration
        // that alters the column, rebuilds the index and re-embeds everything (listings:embed --all).
        Schema::table('listings', function (Blueprint $table) {
            $table->vector('embedding', config()->integer('embedding.dimensions'))->nullable();
            $table->string('embedding_model')->nullable();
            $table->char('embedding_hash', 64)->nullable();
            $table->timestamp('embedded_at')->nullable();
        });

        $m = config()->integer('vector.pgvector.hnsw.m');
        $efConstruction = config()->integer('vector.pgvector.hnsw.ef_construction');

        DB::statement("CREATE INDEX listings_embedding_hnsw ON listings USING hnsw (embedding vector_cosine_ops) WITH (m = {$m}, ef_construction = {$efConstruction})");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS listings_embedding_hnsw');

        Schema::table('listings', function (Blueprint $table) {
            $table->dropColumn(['embedding', 'embedding_model', 'embedding_hash', 'embedded_at']);
        });
    }
};
