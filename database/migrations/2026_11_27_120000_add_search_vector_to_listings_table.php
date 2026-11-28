<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // A generated column: PostgreSQL keeps it current on every insert and update of the source columns, so
        // no application code, observer or trigger has to remember. Title weighs most (A), then make and
        // model (B), then the description (C).
        //
        // The text search configuration is written into the migration, not read from config: a migration must
        // mean the same thing whenever it runs. config('search.fulltext.config') is what queries parse with and
        // must name the same configuration; a test compares it with this column's generation expression.
        // Changing the configuration needs a new migration that recreates the column and its index.
        //
        // ADD COLUMN ... GENERATED ... STORED rewrites the whole table under an exclusive lock, and the plain
        // CREATE INDEX below blocks writes while it builds. That is fine on this stack (20000 rows, about 2 s). A
        // populated production table would need the index built with CREATE INDEX CONCURRENTLY, outside a
        // transaction (this migration would need `public $withinTransaction = false`), and a plan for the rewrite.
        DB::statement(<<<'SQL'
            ALTER TABLE listings ADD COLUMN search_vector tsvector GENERATED ALWAYS AS (
                setweight(to_tsvector('english', coalesce(title, '')), 'A')
                || setweight(to_tsvector('english', coalesce(make, '') || ' ' || coalesce(model, '')), 'B')
                || setweight(to_tsvector('english', coalesce(description, '')), 'C')
            ) STORED
            SQL);

        DB::statement('CREATE INDEX listings_search_vector_gin ON listings USING gin (search_vector)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS listings_search_vector_gin');
        DB::statement('ALTER TABLE listings DROP COLUMN IF EXISTS search_vector');
    }
};
