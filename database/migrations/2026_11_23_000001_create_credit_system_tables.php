<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prepaid credit system.
 *
 * Verifiers top up once and each verification deducts credits, rather than a
 * checkout per request: an HR team screening twenty candidates cannot be sent
 * through a mobile-wallet app switch twenty times.
 *
 * `users.credit_balance` is the authoritative balance and is only ever moved
 * inside a locked transaction that also writes a `credit_transactions` row, so
 * the ledger and the balance can never disagree.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->integer('credit_balance')->default(0)->after('role');
        });

        Schema::create('credit_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // topup | charge | refund | adjustment
            $table->string('type', 20);

            // Signed: positive adds credits, negative spends them. Storing the
            // sign (rather than a separate direction column) makes the running
            // total a plain SUM.
            $table->integer('amount');
            $table->integer('balance_after');

            $table->string('description');

            // What the movement was for, when it relates to a request.
            $table->foreignId('verification_log_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('top_up_request_id')->nullable();

            // Set for manual adjustments made by a Super Admin.
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'created_at']);
        });

        Schema::create('top_up_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->integer('credits');
            $table->integer('amount_mmk');

            // bank_transfer today; gateway names later without a schema change.
            $table->string('method', 30)->default('bank_transfer');

            // Slip / transaction reference the payer types in, plus the scan.
            $table->string('reference')->nullable();
            $table->string('slip_url')->nullable();

            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->text('review_notes')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();

            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('top_up_requests');
        Schema::dropIfExists('credit_transactions');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('credit_balance');
        });
    }
};
