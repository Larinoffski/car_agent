<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('listings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dealer_id')->index()->constrained()->cascadeOnDelete();
            $table->string('make', 64);
            $table->string('model', 64);
            $table->smallInteger('year');
            $table->unsignedInteger('mileage_km');
            $table->unsignedBigInteger('price_cents');
            $table->enum('body_type', ['sedan', 'suv', 'hatchback', 'coupe', 'convertible', 'wagon', 'pickup', 'minivan', 'van']);
            $table->enum('transmission', ['automatic', 'manual']);
            $table->enum('fuel_type', ['gasoline', 'diesel', 'hybrid', 'plug_in_hybrid', 'electric']);
            $table->string('title');
            $table->text('description');
            $table->enum('status', ['active', 'sold'])->default('active');
            $table->timestamps();

            // The two cursor orderings of GET /api/v1/listings; id is the tie-break.
            $table->index(['created_at', 'id']);
            $table->index(['price_cents', 'id']);
        });

        // Laravel maps unsigned integers to plain types on PostgreSQL; keep the sign check in the schema.
        DB::statement('ALTER TABLE listings ADD CONSTRAINT listings_mileage_km_check CHECK (mileage_km >= 0)');
        DB::statement('ALTER TABLE listings ADD CONSTRAINT listings_price_cents_check CHECK (price_cents >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('listings');
    }
};
