<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The messages of a conversation in the order the model saw them. `content` is `json`, not `jsonb`: jsonb
        // reorders the keys of an object, and a replay must be the request the model saw.
        Schema::create('conversation_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            // Null for a message that belongs to no run: the outcome of an action the user confirmed or declined.
            $table->foreignId('turn_id')->nullable()->index()->constrained('conversation_turns')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->enum('role', ['user', 'assistant']);
            $table->json('content');
            $table->timestamps();

            // Also the index on conversation_id, and what makes the order stable: one message per position.
            $table->unique(['conversation_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_messages');
    }
};
