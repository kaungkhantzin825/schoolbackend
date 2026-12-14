<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\University;
use App\Models\User;
use App\Models\VerificationLog;
use App\Models\VerificationOrder;
use App\Support\FrontendUrl;
use App\Support\Octoverse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Pay-per-verification by Visa / Mastercard through the Octoverse gateway.
 *
 *   checkout → gateway's hosted card page → callback / status poll → settle()
 *
 * The check runs only inside settle(), only on a decrypted SUCCESS result
 * whose merchant and amount match the order, and only on the order's single
 * transition out of `pending` (row locked) — so a callback, a status poll and
 * the sweeper racing each other still produce exactly one verification.
 *
 * Card number, expiry and CVV are typed on Octoverse's page and never touch
 * this server, which keeps ACVR out of PCI-DSS card-data scope.
 */
class PaymentController extends Controller
{
    /** gateway_status of an order we gave up on without a gateway answer. */
    public const LOCAL_EXPIRY = 'EXPIRED_LOCAL';

    /** Prices shown on the verification form (display only — the server prices each checkout itself). */
    public function pricing(Request $request)
    {
        return response()->json([
            'requires_payment' => VerificationController::requiresPayment($request->user()),
            'card_available' => Octoverse::configured(),
            'recent_mmk' => (int) config('acvr.pricing.recent_mmk', 1000),
            'archive_mmk' => (int) config('acvr.pricing.archive_mmk', 5000),
            'recent_from_year' => now()->year - 2,
        ]);
    }

    /** Pay for a typed search. */
    public function checkoutSearch(Request $request)
    {
        $v = $request->validate(VerificationController::searchRules());

        if ($blocked = $this->unavailable()) {
            return $blocked;
        }

        return $this->open($request, 'search', VerificationController::priceFor('search', (int) $v['graduation_year']), [
            'university_id' => (int) $v['university_id'],
            'graduate_name' => $v['graduate_name'],
            'father_name' => $v['father_name'],
            'degree' => $v['degree'],
            'graduation_year' => (int) $v['graduation_year'],
            'notes' => $v['notes'] ?? null,
        ]);
    }

    /** Pay for a certificate upload. The scan is stored now, used once paid. */
    public function checkoutDocument(Request $request)
    {
        $request->validate(VerificationController::documentRules());

        if ($blocked = $this->unavailable()) {
            return $blocked;
        }

        try {
            [$stored, $original] = VerificationController::storeDocument($request->file('document'));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 500);
        }

        $response = $this->open($request, 'document', VerificationController::priceFor('document'), [
            'university_id' => (int) $request->university_id,
            'notes' => $request->notes,
            'document_file' => $stored,
            'document_name' => $original,
        ]);

        // The gateway refused: nothing will ever reference the scan.
        if ($response->getStatusCode() >= 400) {
            @unlink(VerificationController::documentDirectory() . DIRECTORY_SEPARATOR . $stored);
        }

        return $response;
    }

    /** State of the caller's order; asks the gateway while it is pending. */
    public function status(Request $request, string $invoice)
    {
        $order = VerificationOrder::where('invoice_no', $invoice)
            ->where('user_id', $request->user()->id)
            ->first();

        abort_unless($order, 404, 'Payment not found.');

        if ($order->status === 'pending' && Octoverse::configured()) {
            try {
                if ($result = Octoverse::inquiry($order->invoice_no)) {
                    self::settle($result, 'inquiry');
                }
            } catch (RuntimeException $e) {
                // Not fatal: the callback or the sweeper will settle it.
            }
        }

        return response()->json(self::present($order->fresh()));
    }

    /**
     * The caller's own card payments, newest first — the Verifier dashboard's
     * Billing tab. Scoped to `user_id`, so a verifier can never see another
     * organisation's invoices or the graduate data inside their payload.
     */
    public function mine(Request $request)
    {
        $page = VerificationOrder::with(['log:id,request_ref,status,result'])
            ->where('user_id', $request->user()->id)
            ->orderByDesc('id')
            ->paginate($this->perPage($request, 20, 100));

        $page->through(function (VerificationOrder $order) {
            $payload = $order->payload ?? [];

            // A human label for "what this payment was for", without exposing
            // the whole payload.
            $label = $order->kind === 'document'
                ? ($payload['document_name'] ?? null)
                : ($payload['graduate_name'] ?? null);

            return [
                'id' => $order->id,
                'invoice_no' => $order->invoice_no,
                'kind' => $order->kind,
                'amount_mmk' => $order->amount_mmk,
                'status' => $order->status,
                'label' => $label,
                'created_at' => $order->created_at,
                'paid_at' => $order->paid_at,
                'message' => $order->status === 'failed'
                    ? ($order->gateway_message ?: 'Payment was not completed.')
                    : null,
                'log' => $order->log ? [
                    'id' => $order->log->id,
                    'request_ref' => $order->log->request_ref,
                    'status' => $order->log->status,
                    'result' => $order->log->result,
                ] : null,
            ];
        });

        return response()->json($page);
    }

    /**
     * Server-to-server result from Octoverse. Unauthenticated by design; the
     * payload is trusted only because it decrypts with our Data Key and names
     * our merchant ID and an order we issued for that exact amount.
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

    /** Super Admin: every card payment, newest first. */
    public function adminIndex(Request $request)
    {
        $query = VerificationOrder::with(['user:id,name,email', 'log:id,request_ref,status,result']);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $page = $query->orderByDesc('id')->paginate($this->perPage($request, 50, 200));
        $page->getCollection()->each->makeHidden('payload');

        return response()->json($page);
    }

    /** Super Admin: ask the gateway again about a pending payment. */
    public function adminRecheck(VerificationOrder $order)
    {
        if ($order->status === 'pending') {
            try {
                if ($result = Octoverse::inquiry($order->invoice_no)) {
                    self::settle($result, 'admin');
                }
            } catch (RuntimeException $e) {
                return response()->json(['message' => $e->getMessage()], 502);
            }
        }

        $fresh = $order->fresh()->load(['user:id,name,email', 'log:id,request_ref,status,result'])->makeHidden('payload');

        return response()->json([
            'message' => $fresh->status === 'pending'
                ? 'The gateway has no completed payment for this invoice yet.'
                : 'Payment is ' . $fresh->status . '.',
            'order' => $fresh,
        ]);
    }

    /**
     * Apply a decrypted gateway result to its order and, on success, run the
     * verification. Idempotent. Null if the result is not for our order.
     */
    public static function settle(array $d, string $source): ?VerificationOrder
    {
        $invoice = (string) ($d['invoiceNo'] ?? '');

        if ((string) ($d['merchantID'] ?? '') !== Octoverse::merchantId() || $invoice === '') {
            Log::warning('Octoverse result for another merchant or no invoice', ['source' => $source]);

            return null;
        }

        return DB::transaction(function () use ($d, $invoice, $source) {
            $order = VerificationOrder::where('invoice_no', $invoice)->lockForUpdate()->first();

            if (!$order) {
                Log::warning('Octoverse result for unknown invoice', ['invoice' => $invoice, 'source' => $source]);

                return null;
            }

            $respCode = (string) ($d['respCode'] ?? '');
            $status = strtoupper((string) ($d['status'] ?? ''));
            $success = $status === 'SUCCESS' && $respCode === '0000';

            // We expire abandoned orders locally; a payment that still lands
            // afterwards must be honoured, not lost.
            $reopenable = $success && $order->status === 'failed' && $order->gateway_status === self::LOCAL_EXPIRY;

            if ($order->status !== 'pending' && !$reopenable) {
                return $order; // already settled — a repeat callback is a no-op
            }

            $gateway = [
                'payment_code' => Str::limit((string) ($d['paymentCode'] ?? ''), 40, '') ?: null,
                'gateway_ref' => Str::limit((string) ($d['tranrefNo'] ?? ''), 64, '') ?: null,
                'bank_ref' => Str::limit((string) ($d['bankTranrefNo'] ?? ''), 64, '') ?: null,
                'gateway_status' => Str::limit($status ?: $respCode, 20, ''),
                'gateway_message' => Str::limit((string) ($d['respMsg'] ?? ''), 250, '') ?: null,
            ];

            if ($success) {
                $paid = (int) round((float) ($d['reqAmount'] ?? $d['txnAmount'] ?? -1));
                $currency = strtoupper((string) ($d['currencyCode'] ?? 'MMK'));

                if ($paid !== (int) $order->amount_mmk || $currency !== 'MMK') {
                    Log::error('Octoverse amount mismatch', [
                        'invoice' => $invoice, 'expected' => $order->amount_mmk, 'paid' => $paid, 'currency' => $currency,
                    ]);
                    $order->update($gateway + ['gateway_message' => 'Amount mismatch — needs manual review']);

                    return $order;
                }

                $order->update($gateway + ['status' => 'paid', 'paid_at' => now()]);
                self::fulfil($order);

                return $order;
            }

            if (in_array($respCode, Octoverse::FINAL_FAILURES, true)) {
                $order->update($gateway + ['status' => 'failed']);

                return $order;
            }

            $order->update($gateway);

            return $order;
        });
    }

    /** Run the paid-for verification. Called once, under the order's lock. */
    private static function fulfil(VerificationOrder $order): void
    {
        $user = User::find($order->user_id);
        if (!$user || $order->verification_log_id) {
            return;
        }

        $p = $order->payload;

        if ($order->kind === 'document') {
            $log = VerificationController::createDocumentLog($p, $user);
        } else {
            $log = VerificationLog::find(VerificationController::runSearch($p, $user)['log_id']);
        }

        $order->update(['verification_log_id' => $log->id]);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function unavailable()
    {
        if (!Octoverse::configured()) {
            return response()->json(['message' => 'Card payment is not available right now. Please try again later.'], 503);
        }

        return null;
    }

    private function open(Request $request, string $kind, int $amount, array $payload)
    {
        $order = VerificationOrder::create([
            'user_id' => $request->user()->id,
            'invoice_no' => 'AV' . strtoupper(Str::random(18)),
            'kind' => $kind,
            'amount_mmk' => $amount,
            'payload' => $payload,
            'status' => 'pending',
        ]);

        try {
            $token = Octoverse::requestToken(
                $order->invoice_no,
                $order->amount_mmk,
                FrontendUrl::path('/payment/return', $request),
                config('acvr.octoverse.callback_url') ?: url('/api/billing/octoverse/callback'),
                ['userDefination1' => 'order:' . $order->id]
            );
        } catch (RuntimeException $e) {
            $order->update([
                'status' => 'failed',
                'gateway_status' => 'ERROR',
                'gateway_message' => Str::limit($e->getMessage(), 250),
            ]);

            return response()->json(['message' => $e->getMessage()], 502);
        }

        if (empty($token['paymenturl'])) {
            $order->update(['status' => 'failed', 'gateway_status' => 'ERROR', 'gateway_message' => 'No payment page']);

            return response()->json(['message' => 'The payment gateway did not return a payment page.'], 502);
        }

        return response()->json([
            'invoice_no' => $order->invoice_no,
            'amount_mmk' => $order->amount_mmk,
            'payment_url' => $token['paymenturl'],
        ], 201);
    }

    /** What the return page needs to show the result. */
    private static function present(VerificationOrder $order): array
    {
        $p = $order->payload ?? [];

        $out = [
            'invoice_no' => $order->invoice_no,
            'status' => $order->status,
            'kind' => $order->kind,
            'amount_mmk' => $order->amount_mmk,
            'message' => $order->status === 'failed' ? ($order->gateway_message ?: 'Payment was not completed.') : null,
            'university' => University::find($p['university_id'] ?? null),
            'form' => $order->kind === 'search' ? [
                'graduateName' => $p['graduate_name'] ?? '',
                'fatherName' => $p['father_name'] ?? '',
                'degree' => $p['degree'] ?? '',
                'graduationYear' => (string) ($p['graduation_year'] ?? ''),
            ] : [
                'graduateName' => pathinfo((string) ($p['document_name'] ?? ''), PATHINFO_FILENAME),
            ],
            'document_name' => $p['document_name'] ?? null,
            'result' => null,
        ];

        if ($order->status === 'paid' && $order->verification_log_id && ($log = VerificationLog::find($order->verification_log_id))) {
            $out['result'] = VerificationController::present($log);
        }

        return $out;
    }
}
