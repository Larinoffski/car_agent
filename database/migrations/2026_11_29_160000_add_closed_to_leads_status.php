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
        // Lossy, not an exact inverse: a closed lead is made `new` again, including the leads of a listing that was marked sold, and
        // a `new` lead can be mailed by NotifyDealer. Closing only ever takes a lead from `new`, so the old constraint can be restored,
        // but what was closed is not known to have been closed. The migration runs outside a transaction, so this UPDATE commits on
        // its own, before the constraint is replaced.
        DB::statement("UPDATE leads SET status = 'new' WHERE status = 'closed'");
        $this->replaceConstraint("'new', 'sent'");
    }

    /**
     * Dropping and adding in one statement leaves no moment without the constraint. NOT VALID makes it check new and changed rows
     * only, so the ALTER does not scan the table while it holds the exclusive lock; VALIDATE then scans under a lock that lets writes through.
     * Validation cannot fail on existing rows: in `up()` the new constraint allows more values than the old one, and in `down()` the
     * UPDATE has already turned every `closed` row back into `new`.
     */
    private function replaceConstraint(string $values): void
    {
        DB::statement("ALTER TABLE leads DROP CONSTRAINT IF EXISTS leads_status_check, ADD CONSTRAINT leads_status_check CHECK (status IN ({$values})) NOT VALID");
        DB::statement('ALTER TABLE leads VALIDATE CONSTRAINT leads_status_check');
    }
};
