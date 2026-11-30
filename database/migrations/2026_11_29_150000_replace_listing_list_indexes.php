<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The indexes of GET /api/v1/listings, chosen by the before and after plans in docs/db-performance.md (ADR 0070).
 *
 * Added: the two cursor orderings, a dealer's newest listings and the three low-selectivity filters, each only over active
 * listings (the endpoint never reads the others), and (make, model, year). Dropped: the two cursor indexes over all listings, which the partial ones
 * replace. `listings_dealer_id_index` stays: it is what the foreign key needs to delete a dealer's listings, sold ones included.
 *
 * Safe on a populated table: every index is built and dropped CONCURRENTLY, which cannot run in a transaction. A build that
 * fails leaves an invalid index of that name; the next run drops it and builds it again, and a valid one is left alone, so
 * the migration can be run again after any failure half-way. The new indexes are built before the old ones go.
 *
 * Run it as a single deploy step: an invalid index is also the in-progress state of a concurrent build, so two `migrate` runs at
 * the same time would drop each other's build. CREATE and DROP INDEX CONCURRENTLY wait for transactions older than the statement,
 * and there is no timeout here, so a long transaction on `listings` delays the migration for as long as it lasts.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** @var array<string, string> name => the part of CREATE INDEX after the name */
    private const array ADDED = [
        'listings_active_created_idx' => "ON listings (created_at, id) WHERE status = 'active'",
        'listings_active_price_idx' => "ON listings (price_cents, id) WHERE status = 'active'",
        'listings_active_dealer_created_idx' => "ON listings (dealer_id, created_at, id) WHERE status = 'active'",
        'listings_make_model_year_idx' => 'ON listings (make, model, year)',
        'listings_active_spec_idx' => "ON listings (body_type, fuel_type, transmission) WHERE status = 'active'",
    ];

    /** @var array<string, string> the two indexes of the create_listings_table migration, under the names Laravel gave them */
    private const array REPLACED = [
        'listings_created_at_id_index' => 'ON listings (created_at, id)',
        'listings_price_cents_id_index' => 'ON listings (price_cents, id)',
    ];

    public function up(): void
    {
        $this->build(self::ADDED);
        $this->drop(array_keys(self::REPLACED));
    }

    public function down(): void
    {
        $this->build(self::REPLACED);
        $this->drop(array_keys(self::ADDED));
    }

    /** @param array<string, string> $indexes */
    private function build(array $indexes): void
    {
        foreach ($indexes as $name => $definition) {
            $valid = $this->validity($name);

            if ($valid === true) {
                continue;
            }
            if ($valid === false) {
                DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$name}");
            }

            DB::statement("CREATE INDEX CONCURRENTLY {$name} {$definition}");
        }
    }

    /** @param list<string> $names */
    private function drop(array $names): void
    {
        foreach ($names as $name) {
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$name}");
        }
    }

    /** Null when there is no such index, else whether a failed build left it invalid. */
    private function validity(string $name): ?bool
    {
        $row = DB::selectOne(
            'SELECT i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ? AND c.relnamespace = current_schema()::regnamespace',
            [$name],
        );

        return $row === null ? null : (bool) data_get($row, 'indisvalid');
    }
};
