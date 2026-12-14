<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Online payments through the Octoverse gateway (KBZ Pay / CB Pay / A+ PIN,
 * QR and web methods). A gateway top-up is an ordinary top_up_requests row
 * with method = "octoverse"; it is approved by the gateway callback instead
 * of by a Super Admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('top_up_requests', function (Blueprint $table) {
            // Octoverse allows 20 characters and rejects a reused number.
            $table->string('invoice_no', 20)->nullable()->unique()->after('method');
            $table->string('payment_code', 40)->nullable()->after('invoice_no');
            $table->string('gateway_ref', 64)->nullable()->after('payment_code');
            $table->string('bank_ref', 64)->nullable()->after('gateway_ref');
            $table->string('gateway_status', 20)->nullable()->after('bank_ref');
            $table->string('gateway_message', 255)->nullable()->after('gateway_status');
            $table->timestamp('paid_at')->nullable()->after('gateway_message');
        });
    }

    public function down(): void
    {
        Schema::table('top_up_requests', function (Blueprint $table) {
            $table->dropUnique(['invoice_no']);
            $table->dropColumn(['invoice_no', 'payment_code', 'gateway_ref', 'bank_ref', 'gateway_status', 'gateway_message', 'paid_at']);
        });
    }
};
