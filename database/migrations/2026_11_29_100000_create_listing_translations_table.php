<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per listing and target language (ADR 0061): the title and description translated at write time,
        // the hash of the source text and translator model they came from, and an embedding with its model and hash
        // (the conventions of ADR 0043). The listing's own row stays the English original and is not touched.
        Schema::create('listing_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('listing_id')->constrained()->cascadeOnDelete();
            $table->string('language', 8);
            $table->string('title');
            $table->text('description');
            $table->char('source_hash', 64);
            $table->string('translator_model');
            $table->timestamps();
            $table->unique(['listing_id', 'language']);
        });

        Schema::table('listing_translations', function (Blueprint $table) {
            $table->vector('embedding', config()->integer('embedding.dimensions'))->nullable();
            $table->string('embedding_model')->nullable();
            $table->char('embedding_hash', 64)->nullable();
            $table->timestamp('embedded_at')->nullable();
        });

        // One generated column serves every language: the text search configuration is chosen per row by its
        // `language`. PostgreSQL accepts that in a generated column because to_tsvector(regconfig, text) is
        // immutable whatever the regconfig value is (the one-argument form is only stable and would be refused).
        // The configurations are written into the migration, as for listings.search_vector: a migration must mean
        // the same thing whenever it runs. App\Shared\Translation\Language::textSearchConfig() names the same
        // configurations and a test compares them with this expression; a new language needs a new migration that
        // recreates the column. Title weighs most (A), then the description (C); make and model are in the title.
        DB::statement(<<<'SQL'
            ALTER TABLE listing_translations ADD COLUMN search_vector tsvector GENERATED ALWAYS AS (
                setweight(to_tsvector(
                    CASE language WHEN 'fr' THEN 'french'::regconfig WHEN 'es' THEN 'spanish'::regconfig ELSE 'simple'::regconfig END,
                    coalesce(title, '')), 'A')
                || setweight(to_tsvector(
                    CASE language WHEN 'fr' THEN 'french'::regconfig WHEN 'es' THEN 'spanish'::regconfig ELSE 'simple'::regconfig END,
                    coalesce(description, '')), 'C')
            ) STORED
            SQL);

        DB::statement('CREATE INDEX listing_translations_search_vector_gin ON listing_translations USING gin (search_vector)');

        // One HNSW index for all languages: a search filters on `language` (and on listing columns through a join).
        // Measured in docs/multilingual.md: the unfiltered French search uses this index; with a selective filter the
        // planner does not and reads the matching listings exactly. A partial index per language would need the
        // language to be a literal in the query.
        $m = config()->integer('vector.pgvector.hnsw.m');
        $efConstruction = config()->integer('vector.pgvector.hnsw.ef_construction');

        DB::statement("CREATE INDEX listing_translations_embedding_hnsw ON listing_translations USING hnsw (embedding vector_cosine_ops) WITH (m = {$m}, ef_construction = {$efConstruction})");
    }

    public function down(): void
    {
        Schema::dropIfExists('listing_translations');
    }
};
