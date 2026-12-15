<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every money column is an integer number of nanodollars (1 USD = 1,000,000,000),
     * the precision Pixelforge bills at, so no amount is ever rounded or stored as a float.
     */
    public function up(): void
    {
        Schema::create('generations', function (Blueprint $table) {
            // Our own id. It doubles as the Idempotency-Key and as metadata.generation_id
            // at Pixelforge, so a webhook can be matched even before the create call returns.
            $table->ulid('id')->primary();
            // Generations are our financial records: they outlive a deleted account.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider_id')->nullable()->unique();
            $table->string('status', 20)->default('queued')->index();

            $table->text('prompt');
            $table->string('size', 20);
            $table->string('quality', 20);
            $table->json('reference_images');

            // Quoted up front: the expected price, and the most it can cost (held from the balance).
            $table->unsignedInteger('markup_bps');
            $table->unsignedBigInteger('estimated_price_nanos');
            $table->unsignedBigInteger('max_price_nanos');

            // Known only once Pixelforge reports the generation as succeeded.
            $table->unsignedInteger('input_text_tokens')->nullable();
            $table->unsignedInteger('input_image_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('reasoning_tokens')->nullable();
            $table->json('rates')->nullable();
            $table->unsignedBigInteger('provider_cost_nanos')->nullable();
            $table->unsignedBigInteger('price_nanos')->nullable();

            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();

            $table->unsignedSmallInteger('submit_attempts')->default(0);
            // Set when a submit attempt ended without a clear answer from Pixelforge, so the
            // generation may exist there. From then on we never fail it on our own guess.
            $table->timestamp('submission_uncertain_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable()->index();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('generations');
    }
};
