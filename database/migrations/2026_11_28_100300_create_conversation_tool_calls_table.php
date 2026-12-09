<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The registry tool calls of a conversation. `listing_ids` and `citations` are what the result showed to the
        // model: the grounding of a later turn is rebuilt from them (ADR 0055).
        Schema::create('conversation_tool_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('turn_id')->index()->constrained('conversation_turns')->cascadeOnDelete();
            $table->unsignedInteger('position');
            // As the model named it. Not unique: the ids of two turns may repeat.
            $table->string('tool_use_id');
            $table->string('name');
            $table->json('input');
            $table->text('result_content');
            $table->boolean('is_error');
            $table->json('listing_ids');
            $table->json('citations');
            $table->unsignedInteger('duration_ms');
            $table->timestamps();

            // Also the index on conversation_id: it is the leading column.
            $table->unique(['conversation_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_tool_calls');
    }
};
