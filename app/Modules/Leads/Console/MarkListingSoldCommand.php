<?php

namespace App\Modules\Leads\Console;

use App\Modules\Leads\Actions\MarkListingSold;
use App\Modules\Leads\Locking\LeadLocksBusy;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class MarkListingSoldCommand extends Command
{
    protected $signature = 'listings:mark-sold {id : The listing id}';

    protected $description = 'Mark a listing sold and close its leads that are still new, in one transaction';

    public function handle(MarkListingSold $action): int
    {
        $id = filter_var($this->argument('id'), FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            $this->error('The id must be a positive integer.');

            return self::FAILURE;
        }

        try {
            $closed = $action->handle($id);
        } catch (ModelNotFoundException) {
            $this->error("Listing {$id} not found.");

            return self::FAILURE;
        } catch (LeadLocksBusy $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Listing {$id} is sold; closed {$closed} new lead(s).");

        return self::SUCCESS;
    }
}
