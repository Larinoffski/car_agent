<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $config = config()->string('search.fulltext.config');

        // The configuration name is interpolated into DDL, where it cannot be a binding.
        if (preg_match('/^[a-z_]+$/', $config) !== 1) {
            throw new InvalidArgumentException("Invalid text search configuration name [{$config}].");
        }

        // A generated column: PostgreSQL keeps it current on every insert and update of the source columns, so
        // no application code, observer or trigger has to remember. Title weighs most (A), then make and
        // model (B), then the description (C). Changing the configuration needs a migration like this one.
        DB::statement(<<<SQL
            ALTER TABLE listings ADD COLUMN search_vector tsvector GENERATED ALWAYS AS (
                setweight(to_tsvector('{$config}', coalesce(title, '')), 'A')
                || setweight(to_tsvector('{$config}', coalesce(make, '') || ' ' || coalesce(model, '')), 'B')
                || setweight(to_tsvector('{$config}', coalesce(description, '')), 'C')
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
