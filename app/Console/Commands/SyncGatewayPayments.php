<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\VerificationController;
use App\Models\VerificationOrder;
use App\Support\Octoverse;
use Illuminate\Console\Command;

/**
 * Safety net for card payments whose callback never arrived (server down,
 * network blip): asks the gateway about each open order and closes the ones
 * nobody paid. A payment that lands after we close it is still honoured.
 * Certificate scans of orders that were never paid are deleted after a week.
 */
class SyncGatewayPayments extends Command
{
    protected $signature = 'billing:sync-payments {--expire-after=120 : Minutes before an unpaid order is closed}';

    protected $description = 'Settle pending card payments from the gateway and close abandoned ones';

    public function handle(): int
    {
        $settled = $expired = $purged = 0;

        if (Octoverse::configured()) {
            $expireAfter = max(30, (int) $this->option('expire-after'));

            VerificationOrder::where('status', 'pending')
                ->where('created_at', '<=', now()->subMinutes(5))
                ->orderBy('id')
                ->limit(200)
                ->get()
                ->each(function (VerificationOrder $order) use ($expireAfter, &$settled, &$expired) {
                    try {
                        $result = Octoverse::inquiry($order->invoice_no);
                    } catch (\RuntimeException $e) {
                        return; // gateway down — try next run
                    }

                    if ($result) {
                        $fresh = PaymentController::settle($result, 'sweeper');
                        if ($fresh && $fresh->status !== 'pending') {
                            $settled++;

                            return;
                        }
                    }

                    if ($order->created_at->lte(now()->subMinutes($expireAfter))) {
                        $expired += VerificationOrder::whereKey($order->id)->where('status', 'pending')->update([
                            'status' => 'failed',
                            'gateway_status' => PaymentController::LOCAL_EXPIRY,
                            'gateway_message' => 'Payment was not completed.',
                        ]);
                    }
                });
        }

        // Unpaid uploads hold personal data; keep them only a week in case a
        // very late payment still lands.
        VerificationOrder::where('kind', 'document')
            ->where('status', 'failed')
            ->whereNull('verification_log_id')
            ->where('updated_at', '<=', now()->subDays(7))
            ->get()
            ->each(function (VerificationOrder $order) use (&$purged) {
                $p = $order->payload;
                if (!empty($p['document_file'])) {
                    @unlink(VerificationController::documentDirectory() . DIRECTORY_SEPARATOR . basename($p['document_file']));
                    $p['document_file'] = null;
                    $order->update(['payload' => $p]);
                    $purged++;
                }
            });

        $this->info("Settled $settled, closed $expired, purged $purged scans.");

        return self::SUCCESS;
    }
}
