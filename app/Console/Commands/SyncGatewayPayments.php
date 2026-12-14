<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\PaymentController;
use App\Models\TopUpRequest;
use App\Support\Octoverse;
use Illuminate\Console\Command;

/**
 * Safety net for online payments whose callback never arrived (server down,
 * network blip): asks the gateway about each open invoice, and closes the
 * ones nobody paid. A payment that lands after we close it is still credited.
 */
class SyncGatewayPayments extends Command
{
    protected $signature = 'billing:sync-payments {--expire-after=120 : Minutes before an unpaid invoice is closed}';

    protected $description = 'Settle pending Octoverse payments from the gateway and close abandoned ones';

    public function handle(): int
    {
        if (!Octoverse::configured()) {
            $this->info('Octoverse is not configured; nothing to do.');

            return self::SUCCESS;
        }

        $expireAfter = max(30, (int) $this->option('expire-after'));
        $settled = $expired = 0;

        TopUpRequest::where('method', 'octoverse')
            ->where('status', 'pending')
            ->where('created_at', '<=', now()->subMinutes(5))
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->each(function (TopUpRequest $row) use ($expireAfter, &$settled, &$expired) {
                try {
                    $result = Octoverse::inquiry($row->invoice_no);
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

                if ($row->created_at->lte(now()->subMinutes($expireAfter))) {
                    $n = TopUpRequest::whereKey($row->id)->where('status', 'pending')->update([
                        'status' => 'rejected',
                        'gateway_status' => PaymentController::LOCAL_EXPIRY,
                        'review_notes' => 'Payment was not completed.',
                        'reviewed_at' => now(),
                    ]);
                    $expired += $n;
                }
            });

        $this->info("Settled $settled, closed $expired.");

        return self::SUCCESS;
    }
}
