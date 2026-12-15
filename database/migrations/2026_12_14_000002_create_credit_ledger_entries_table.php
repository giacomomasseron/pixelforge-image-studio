<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An append-only ledger: a user's balance is the sum of their entries.
     * Credits are positive, charges negative, both in nanodollars.
     */
    public function up(): void
    {
        Schema::create('credit_ledger_entries', function (Blueprint $table) {
            $table->id();
            // Like generations, entries are kept when their user deletes the account.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 30);
            $table->bigInteger('amount_nanos');
            $table->foreignUlid('generation_id')->nullable()->constrained();
            $table->timestamps();

            // The database itself refuses a second charge for the same generation.
            $table->unique(['generation_id', 'type']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_ledger_entries');
    }
};
