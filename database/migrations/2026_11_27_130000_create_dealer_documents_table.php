<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dealer_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dealer_id')->index()->constrained()->cascadeOnDelete();
            $table->enum('topic', ['warranty', 'trade_in', 'financing', 'service', 'returns']);
            $table->string('title');
            $table->text('body');
            // What the chunks of this document were built from (ADR 0048): the SHA-256 of the body and the
            // "size:overlap" the chunker ran with. Null until the document is indexed.
            $table->char('content_hash', 64)->nullable();
            $table->string('chunked_with', 32)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dealer_documents');
    }
};
