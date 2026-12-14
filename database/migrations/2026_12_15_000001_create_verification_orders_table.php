<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pay-per-verification. A verifier's request waits here, unpaid, until the
 * card payment (Octoverse, Visa / Mastercard) succeeds — only then is the
 * check run and its verification_log created.
 *
 * Replaces the prepaid credit system. The old credit tables are left in
 * place so their history is not lost, but nothing reads or writes them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('verification_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // Octoverse allows 20 characters and rejects a reused number.
            $table->string('invoice_no', 20)->unique();

            // search: typed details. document: uploaded certificate scan.
            $table->string('kind', 20);
            $table->integer('amount_mmk');

            // What to run once paid — the validated form, never re-read from the client.
            $table->json('payload');

            $table->enum('status', ['pending', 'paid', 'failed'])->default('pending');
            $table->foreignId('verification_log_id')->nullable()->constrained('verification_logs')->nullOnDelete();

            $table->string('payment_code', 40)->nullable();
            $table->string('gateway_ref', 64)->nullable();
            $table->string('bank_ref', 64)->nullable();
            $table->string('gateway_status', 20)->nullable();
            $table->string('gateway_message', 255)->nullable();
            $table->timestamp('paid_at')->nullable();

            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('verification_orders');
    }
};
