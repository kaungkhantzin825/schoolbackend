<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TopUpRequest;
use App\Models\User;
use App\Support\CreditLedger;
use App\Support\FrontendUrl;
use App\Support\GatewayRefused;
use App\Support\Octoverse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Online credit top-ups through the Octoverse gateway.
 *
 * Credits are issued only by settle(), only on a decrypted SUCCESS result
 * whose merchant and amount match the invoice, and only on the row's single
 * transition out of `pending` (row locked) — so a callback, a status poll and
 * the sweeper racing each other still credit once.
 */
class PaymentController extends Controller
{
    /** Gateway tokens are valid 15 minutes; keep them a little less. */
    private const TOKEN_TTL = 14 * 60;

    /** gateway_status of an invoice we gave up on without a gateway answer. */
    public const LOCAL_EXPIRY = 'EXPIRED_LOCAL';

    /** Start a payment: create the invoice and open it at the gateway. */
    public function start(Request $request)
    {
        if (!Octoverse::configured()) {
            return response()->json(['message' => 'Online payment is not available yet. Please use bank transfer.'], 503);
        }

        $rate = (int) config('acvr.credits.mmk_per_credit', 1000);
        $maxCredits = max(1, intdiv((int) config('acvr.octoverse.max_amount', 5000000), max($rate, 1)));

        $validated = $request->validate([
            'credits' => "required|integer|min:1|max:$maxCredits",
        ]);

        $user = $request->user();

        $topUp = TopUpRequest::create([
            'user_id' => $user->id,
            'credits' => $validated['credits'],
            'amount_mmk' => $validated['credits'] * $rate,
            'method' => 'octoverse',
            'status' => 'pending',
        ]);

        // ≤20 chars and never reused: id + random tail.
        $topUp->invoice_no = 'AC' . str_pad((string) $topUp->id, 8, '0', STR_PAD_LEFT) . strtoupper(Str::random(10));
        $topUp->save();

        try {
            $token = Octoverse::requestToken(
                $topUp->invoice_no,
                $topUp->amount_mmk,
                FrontendUrl::path('/payment/return', $request),
                $this->callbackUrl(),
                ['userDefination1' => 'topup:' . $topUp->id]
            );
        } catch (RuntimeException $e) {
            $topUp->update([
                'status' => 'rejected',
                'gateway_status' => 'ERROR',
                'review_notes' => 'Could not open the payment.',
                'gateway_message' => Str::limit($e->getMessage(), 250),
            ]);

            return response()->json(['message' => $e->getMessage()], 502);
        }

        $methods = [];
        if (!empty($token['accessToken']) && !empty($token['paymentToken'])) {
            Cache::put($this->cacheKey($topUp), [
                'access' => $token['accessToken'],
                'payment' => $token['paymentToken'],
            ], self::TOKEN_TTL);

            try {
                $methods = Octoverse::paymentList($token['accessToken'], $token['paymentToken']);
            } catch (RuntimeException $e) {
                // The hosted page still works without the list.
                $methods = [];
            }
        }

        return response()->json([
            'invoice_no' => $topUp->invoice_no,
            'credits' => $topUp->credits,
            'amount_mmk' => $topUp->amount_mmk,
            'payment_url' => $token['paymenturl'] ?? null,
            'methods' => $methods,
            'expires_in' => self::TOKEN_TTL,
        ], 201);
    }

    /** Pay an open invoice with one method (KBZ_PIN, CB_PIN, QR, web …). */
    public function pay(Request $request, string $invoice)
    {
        $topUp = $this->ownInvoice($request, $invoice);

        $validated = $request->validate([
            'payment_code' => ['required', 'string', 'max:40', 'regex:/^[A-Z0-9_]+$/'],
            'phone' => ['nullable', 'string', 'regex:/^09\d{7,9}$/'],
            'name' => 'nullable|string|min:3|max:30',
        ]);

        if ($topUp->status !== 'pending') {
            return response()->json(['message' => 'This payment is already ' . $topUp->status . '.'], 422);
        }

        $tokens = Cache::get($this->cacheKey($topUp));
        if (!$tokens) {
            return response()->json([
                'message' => 'This payment session has expired. Please start a new payment.',
            ], 410);
        }

        $payer = array_filter([
            'phoneNo' => $validated['phone'] ?? null,
            'name' => $validated['name'] ?? null,
        ]);

        // The gateway requires phoneNo on every dopay; wallets that push the
        // request use it to find the account.
        if (empty($payer['phoneNo'])) {
            return response()->json([
                'message' => 'Enter the phone number registered with your wallet (09xxxxxxxxx).',
                'errors' => ['phone' => ['Phone number is required.']],
            ], 422);
        }

        try {
            $next = Octoverse::doPay($tokens['access'], $tokens['payment'], $validated['payment_code'], $payer);
        } catch (GatewayRefused $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->respCode], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $topUp->update(['payment_code' => $validated['payment_code']]);

        return response()->json(['invoice_no' => $topUp->invoice_no, 'next' => $next]);
    }

    /** Current state of the caller's invoice; asks the gateway while pending. */
    public function status(Request $request, string $invoice)
    {
        $topUp = $this->ownInvoice($request, $invoice);

        if ($topUp->status === 'pending' && Octoverse::configured()) {
            try {
                $result = Octoverse::inquiry($topUp->invoice_no);
                if ($result) {
                    $topUp = self::settle($result, 'inquiry') ?? $topUp;
                }
            } catch (RuntimeException $e) {
                // Not fatal: the callback or the sweeper will settle it.
            }
        }

        return response()->json($this->present($topUp->fresh()));
    }

    /**
     * Server-to-server result from Octoverse. Unauthenticated by design; the
     * payload is trusted only because it decrypts with our Data Key and names
     * our merchant ID and an invoice we issued for that exact amount.
     */
    public function callback(Request $request)
    {
        $data = Octoverse::configured() ? Octoverse::decrypt($request->input('data')) : null;

        if (!$data) {
            Log::warning('Octoverse callback: undecryptable', ['ip' => $request->ip()]);

            return response()->json(['respCode' => '0001', 'respMsg' => 'Invalid data'], 400);
        }

        self::settle($data, 'callback');

        return response()->json(['respCode' => '0000', 'respMsg' => 'Success']);
    }

    /**
     * Apply a decrypted gateway result to its invoice. Idempotent.
     * Returns the row, or null if the result is not for one of our invoices.
     */
    public static function settle(array $d, string $source): ?TopUpRequest
    {
        $invoice = (string) ($d['invoiceNo'] ?? '');

        if ((string) ($d['merchantID'] ?? '') !== Octoverse::merchantId() || $invoice === '') {
            Log::warning('Octoverse result for another merchant or no invoice', ['source' => $source]);

            return null;
        }

        return DB::transaction(function () use ($d, $invoice, $source) {
            $row = TopUpRequest::where('invoice_no', $invoice)
                ->where('method', 'octoverse')
                ->lockForUpdate()
                ->first();

            if (!$row) {
                Log::warning('Octoverse result for unknown invoice', ['invoice' => $invoice, 'source' => $source]);

                return null;
            }

            $respCode = (string) ($d['respCode'] ?? '');
            $status = strtoupper((string) ($d['status'] ?? ''));
            $success = $status === 'SUCCESS' && $respCode === '0000';

            // We expire abandoned invoices locally; a payment that still lands
            // afterwards must be credited, not lost.
            $reopenable = $success && $row->status === 'rejected' && $row->gateway_status === self::LOCAL_EXPIRY;

            if ($row->status !== 'pending' && !$reopenable) {
                return $row; // already settled — a repeat callback is a no-op
            }
            $gateway = [
                'payment_code' => Str::limit((string) ($d['paymentCode'] ?? $row->payment_code), 40, ''),
                'gateway_ref' => Str::limit((string) ($d['tranrefNo'] ?? ''), 64, '') ?: null,
                'bank_ref' => Str::limit((string) ($d['bankTranrefNo'] ?? ''), 64, '') ?: null,
                'gateway_status' => Str::limit($status ?: $respCode, 20, ''),
                'gateway_message' => Str::limit((string) ($d['respMsg'] ?? ''), 250, '') ?: null,
            ];

            if ($success) {
                $paid = (int) round((float) ($d['reqAmount'] ?? $d['txnAmount'] ?? -1));
                $currency = strtoupper((string) ($d['currencyCode'] ?? 'MMK'));

                if ($paid !== (int) $row->amount_mmk || $currency !== 'MMK') {
                    Log::error('Octoverse amount mismatch', [
                        'invoice' => $invoice, 'expected' => $row->amount_mmk, 'paid' => $paid, 'currency' => $currency,
                    ]);
                    $row->update($gateway + ['gateway_message' => 'Amount mismatch — needs manual review']);

                    return $row;
                }

                $row->update($gateway + [
                    'status' => 'approved',
                    'paid_at' => now(),
                    'reviewed_at' => now(),
                    'review_notes' => 'Paid online',
                    'reference' => $gateway['gateway_ref'],
                ]);

                $user = User::find($row->user_id);
                if ($user) {
                    CreditLedger::topUp(
                        $user,
                        $row->credits,
                        'Online payment — ' . number_format($row->amount_mmk) . ' MMK'
                            . ($gateway['payment_code'] ? ' via ' . $gateway['payment_code'] : '')
                            . ($gateway['gateway_ref'] ? ' (ref: ' . $gateway['gateway_ref'] . ')' : ''),
                        $row->id
                    );
                }

                return $row;
            }

            if (in_array($respCode, Octoverse::FINAL_FAILURES, true)) {
                $row->update($gateway + [
                    'status' => 'rejected',
                    'reviewed_at' => now(),
                    'review_notes' => $gateway['gateway_message'] ?: 'Payment was not completed.',
                ]);

                return $row;
            }

            $row->update($gateway);

            return $row;
        });
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function ownInvoice(Request $request, string $invoice): TopUpRequest
    {
        $row = TopUpRequest::where('invoice_no', $invoice)
            ->where('method', 'octoverse')
            ->where('user_id', $request->user()->id)
            ->first();

        abort_unless($row, 404, 'Payment not found.');

        return $row;
    }

    private function present(TopUpRequest $t): array
    {
        return [
            'invoice_no' => $t->invoice_no,
            'status' => $t->status,
            'credits' => $t->credits,
            'amount_mmk' => $t->amount_mmk,
            'payment_code' => $t->payment_code,
            'reference' => $t->gateway_ref,
            'message' => $t->status === 'rejected' ? $t->review_notes : null,
            'paid_at' => $t->paid_at,
            'balance' => CreditLedger::balanceOf($t->user()->first()),
        ];
    }

    private function cacheKey(TopUpRequest $t): string
    {
        return 'octoverse:tokens:' . $t->invoice_no;
    }

    private function callbackUrl(): string
    {
        return config('acvr.octoverse.callback_url') ?: url('/api/billing/octoverse/callback');
    }
}
