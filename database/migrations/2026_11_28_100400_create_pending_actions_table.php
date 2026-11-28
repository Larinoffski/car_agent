<?php

use App\Modules\Agent\Conversation\PendingActionStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An action that the model proposed and a person has not yet confirmed (ADR 0058). The payload holds the
        // contact details that a confirmed lead is created from.
        Schema::create('pending_actions', function (Blueprint $table) {
            $table->id();
            // What the client sees as the id of the action.
            $table->uuid('public_id')->unique();
            $table->foreignId('conversation_id')->index()->constrained()->cascadeOnDelete();
            $table->string('type', 64);
            $table->json('payload');
            // What the person was shown to confirm; kept as shown.
            $table->text('summary');
            $table->enum('status', array_column(PendingActionStatus::cases(), 'value'));
            $table->timestamp('expires_at');
            $table->timestamp('resolved_at')->nullable();
            // The lead a confirmed action created; unique, so that no action makes two.
            $table->foreignId('lead_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        // At most one pending action per conversation, enforced by the database and not only by the code.
        DB::statement("CREATE UNIQUE INDEX pending_actions_one_pending_per_conversation ON pending_actions (conversation_id) WHERE status = 'pending'");
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_actions');
    }
};
