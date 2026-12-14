<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CreditTransaction;
use App\Models\TopUpRequest;
use App\Models\User;
use App\Support\CreditLedger;
use App\Support\Octoverse;
use App\Support\UploadSafety;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BillingController extends Controller
{
    /** Balance, prices and payment instructions for the signed-in verifier. */
    public function summary(Request $request)
    {
        $user = $request->user();
        $rate = (int) config('acvr.credits.mmk_per_credit', 1000);

        return response()->json([
            'balance' => CreditLedger::balanceOf($user),
            'billable' => CreditLedger::isBillable($user),
            'prices' => [
                'instant_check' => CreditLedger::priceOf('instant_check'),
                'archive_review' => CreditLedger::priceOf('archive_review'),
            ],
            'mmk_per_credit' => $rate,
            'refund_on_reject' => (bool) config('acvr.credits.refund_on_reject', true),
            'bank' => [
                'name' => config('acvr.credits.bank_name'),
                'account_name' => config('acvr.credits.bank_account_name'),
                'account_number' => config('acvr.credits.bank_account_number'),
            ],
            'pending_top_ups' => TopUpRequest::where('user_id', $user->id)
                ->where('method', 'bank_transfer')
                ->where('status', 'pending')
                ->count(),
            'online_payment' => Octoverse::configured(),
            'online_max_credits' => max(1, intdiv((int) config('acvr.octoverse.max_amount', 5000000), max($rate, 1))),
        ]);
    }

    /** The signed-in verifier's own ledger. */
    public function transactions(Request $request)
    {
        return response()->json(
            CreditTransaction::where('user_id', $request->user()->id)
                ->orderByDesc('id')
                ->paginate($this->perPage($request, 25, 100))
        );
    }

    /** The signed-in verifier's own top-up requests. */
    public function myTopUps(Request $request)
    {
        return response()->json(
            TopUpRequest::where('user_id', $request->user()->id)
                ->orderByDesc('id')
                ->paginate($this->perPage($request, 25, 100))
        );
    }

    /**
     * Ask for credits after paying by bank transfer.
     *
     * No credits are issued here — a Super Admin confirms the transfer first.
     * The MMK amount is computed from config, never taken from the client.
     */
    public function requestTopUp(Request $request)
    {
        $validated = $request->validate([
            'credits' => 'required|integer|min:1|max:100000',
            'reference' => 'nullable|string|max:255',
            // Only a slip uploaded through /billing/upload-slip. An arbitrary
            // https:// link would put a verifier-chosen site behind the
            // admin's "View slip" button.
            'slip_url' => ['nullable', 'string', 'max:255', 'regex:/^\/uploads\/payment-slips\/[A-Za-z0-9_.-]+$/'],
        ]);

        $user = $request->user();
        $rate = (int) config('acvr.credits.mmk_per_credit', 1000);

        // One open request at a time: several pending rows for the same
        // transfer invite double-crediting when an admin approves them all.
        // The user row is locked so two simultaneous submits cannot both pass
        // the "nothing pending" check.
        $topUp = DB::transaction(function () use ($user, $validated, $rate) {
            User::whereKey($user->getKey())->lockForUpdate()->first();

            if (TopUpRequest::where('user_id', $user->id)->where('method', 'bank_transfer')->where('status', 'pending')->exists()) {
                return null;
            }

            return TopUpRequest::create([
                'user_id' => $user->id,
                'credits' => $validated['credits'],
                'amount_mmk' => $validated['credits'] * $rate,
                'method' => 'bank_transfer',
                'reference' => $validated['reference'] ?? null,
                'slip_url' => $validated['slip_url'] ?? null,
                'status' => 'pending',
            ]);
        });

        if (!$topUp) {
            return response()->json([
                'message' => 'You already have a top-up awaiting confirmation. Please wait for it to be reviewed.',
            ], 422);
        }

        return response()->json([
            'message' => 'Top-up submitted. Credits are added once our team confirms your transfer.',
            'top_up' => $topUp,
        ], 201);
    }

    /** Payment slip upload (same storage pattern as student photos). */
    public function uploadSlip(Request $request)
    {
        $request->validate([
            'slip' => 'required|file|mimes:jpeg,jpg,png,webp,pdf|max:4096',
        ]);

        $file = $request->file('slip');
        $directory = public_path('uploads/payment-slips');

        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return response()->json([
                'message' => 'Upload folder could not be created on the server. Create "public/uploads/payment-slips" and make it writable (chmod 775).',
            ], 500);
        }

        if (!is_writable($directory)) {
            return response()->json([
                'message' => 'Upload folder is not writable on the server. Run: chmod -R 775 public/uploads',
            ], 500);
        }

        // Extension from the file's content, never the client's filename, and
        // an unguessable name: slips show bank details and sit in a public
        // folder. uniqid() is just the clock in hex.
        $name = UploadSafety::storedName($file, 'slip', 'slip');

        try {
            $file->move($directory, $name);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'The slip could not be saved on the server.'], 500);
        }

        return response()->json(['url' => '/uploads/payment-slips/' . $name]);
    }

    /* ────────── Super Admin ────────── */

    public function index(Request $request)
    {
        $query = TopUpRequest::with('user:id,name,email,role');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        return response()->json(
            $query->orderByDesc('id')->paginate($this->perPage($request, 50, 200))
        );
    }

    /**
     * Confirm or decline a transfer. Credits are issued here and nowhere else,
     * and only on the transition into `approved`, so re-approving an already
     * approved request cannot double-credit the account.
     */
    public function review(Request $request, TopUpRequest $topUpRequest)
    {
        $validated = $request->validate([
            'status' => 'required|in:approved,rejected',
            'review_notes' => 'nullable|string|max:1000',
        ]);

        // Online payments are settled by the gateway result only. Approving by
        // hand would hand out unpaid credits; rejecting would strand a payment
        // that is still completing. Use recheck() instead.
        if ($topUpRequest->isGateway()) {
            return response()->json([
                'message' => 'Online payments are confirmed by the payment gateway. Use "Check with gateway" instead.',
            ], 422);
        }

        // Lock the row and re-read its status inside the transaction. Checking
        // the route-bound copy is not enough: two admins (or one double click)
        // both saw "pending" and both issued the credits — 160 instead of 80
        // in the concurrency suite.
        $reviewed = DB::transaction(function () use ($topUpRequest, $validated, $request) {
            $locked = TopUpRequest::whereKey($topUpRequest->getKey())->lockForUpdate()->first();

            if (!$locked || $locked->status !== 'pending') {
                return false;
            }

            $locked->update([
                'status' => $validated['status'],
                'review_notes' => $validated['review_notes'] ?? null,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);

            if ($validated['status'] === 'approved') {
                $user = User::find($locked->user_id);

                if ($user) {
                    CreditLedger::topUp(
                        $user,
                        $locked->credits,
                        'Top-up confirmed — ' . number_format($locked->amount_mmk) . ' MMK'
                            . ($locked->reference ? ' (ref: ' . $locked->reference . ')' : ''),
                        $locked->id,
                        $request->user()->id
                    );
                }
            }

            return true;
        });

        if (!$reviewed) {
            return response()->json([
                'message' => 'This top-up has already been reviewed.',
            ], 422);
        }

        return response()->json([
            'message' => $validated['status'] === 'approved'
                ? 'Top-up approved and credits added.'
                : 'Top-up rejected.',
            'top_up' => $topUpRequest->fresh()->load('user:id,name,email'),
        ]);
    }

    /** Manual correction by a Super Admin, in either direction. */
    public function adjust(Request $request, User $user)
    {
        $validated = $request->validate([
            'credits' => 'required|integer|not_in:0|min:-100000|max:100000',
            'reason' => 'required|string|max:255',
        ]);

        CreditLedger::adjust(
            $user,
            $validated['credits'],
            'Adjustment — ' . $validated['reason'],
            $request->user()->id
        );

        return response()->json([
            'message' => 'Balance adjusted.',
            'balance' => CreditLedger::balanceOf($user->fresh()),
        ]);
    }

    /** Ask the gateway again about an online payment that is still pending. */
    public function recheck(TopUpRequest $topUpRequest)
    {
        if (!$topUpRequest->isGateway() || !$topUpRequest->invoice_no) {
            return response()->json(['message' => 'Only online payments can be checked with the gateway.'], 422);
        }

        if ($topUpRequest->status === 'pending') {
            try {
                $result = Octoverse::inquiry($topUpRequest->invoice_no);
            } catch (\RuntimeException $e) {
                return response()->json(['message' => $e->getMessage()], 502);
            }

            if ($result) {
                PaymentController::settle($result, 'admin');
            }
        }

        $fresh = $topUpRequest->fresh()->load('user:id,name,email');

        return response()->json([
            'message' => $fresh->status === 'pending'
                ? 'The gateway has no completed payment for this invoice yet.'
                : 'Payment is ' . $fresh->status . '.',
            'top_up' => $fresh,
        ]);
    }
}
