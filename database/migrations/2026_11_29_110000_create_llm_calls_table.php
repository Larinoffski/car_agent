<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per model call attempt, retries and failures included (ADR 0064). No prompt, no completion: a
        // conversation holds contact details, so the row says what happened and what it cost, never what was said.
        Schema::create('llm_calls', function (Blueprint $table) {
            $table->id();
            // Correlation: the X-Request-Id of the request, when there was one (an artisan run has none).
            $table->string('request_id', 64)->nullable();
            // The row is kept when its conversation is purged, with the link cleared: the cost stays in the report.
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('turn_position')->nullable();
            // What the call was for: agent, judge.
            $table->string('purpose', 32);
            $table->string('provider', 32);
            // The model that answered (or was asked, when none did): the fallback model on a fallback attempt.
            $table->string('model', 128);
            $table->boolean('is_fallback')->default(false);
            $table->unsignedSmallInteger('attempt');
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            // Integer micro-units of currency (1 000 000 = 1 unit); null when the model has no price (never a guess).
            $table->unsignedBigInteger('cost_micros')->nullable();
            $table->unsignedInteger('latency_ms');
            // A StopReason value; null when the call failed.
            $table->string('stop_reason', 32)->nullable();
            // The names of the tools the model asked for, a JSON list.
            $table->jsonb('tool_names')->default('[]');
            // The short class name of the failure and its sanitised message; both null when the call succeeded.
            $table->string('error_class', 64)->nullable();
            $table->string('error_message', 200)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            // llm:usage and the retention delete read by time; the cost ceiling by conversation; a request id lookup by id.
            $table->index('created_at');
            $table->index('conversation_id');
            $table->index('request_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('llm_calls');
    }
};
