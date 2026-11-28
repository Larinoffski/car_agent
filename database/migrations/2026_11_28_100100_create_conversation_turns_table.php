<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per agent run: what the user asked, what the run answered and what it cost.
        Schema::create('conversation_turns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->text('user_message');
            // The grounded answer as the client sees it: answer, listing_ids, citations, follow_up_questions.
            $table->json('answer');
            // A StopCause value; a string and not an enum column, so a new cause needs no migration.
            $table->string('stop_cause', 32);
            $table->unsignedSmallInteger('steps');
            $table->unsignedInteger('input_tokens');
            $table->unsignedInteger('output_tokens');
            $table->timestamps();

            // Also the index on conversation_id: it is the leading column.
            $table->unique(['conversation_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_turns');
    }
};
