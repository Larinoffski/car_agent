<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Not in a transaction, so that the exclusive lock of the ALTER is released before the validation scans the table.
    public $withinTransaction = false;

    public function up(): void
    {
        $this->replaceConstraint("'new', 'sent', 'closed'");
    }

    public function down(): void
    {
        // Closing only ever takes a lead from `new`, so reopening is its exact inverse, and the old constraint can be restored.
        DB::statement("UPDATE leads SET status = 'new' WHERE status = 'closed'");
        $this->replaceConstraint("'new', 'sent'");
    }

    /**
     * Dropping and adding in one statement leaves no moment without the constraint. NOT VALID makes it check new and changed rows
     * only, so the ALTER does not scan the table while it holds the exclusive lock; VALIDATE then scans under a lock that lets writes through.
     * The constraint is wider than the old one or a rewrite of it after the rows were reopened, so validation cannot fail on existing rows.
     */
    private function replaceConstraint(string $values): void
    {
        DB::statement("ALTER TABLE leads DROP CONSTRAINT IF EXISTS leads_status_check, ADD CONSTRAINT leads_status_check CHECK (status IN ({$values})) NOT VALID");
        DB::statement('ALTER TABLE leads VALIDATE CONSTRAINT leads_status_check');
    }
};
