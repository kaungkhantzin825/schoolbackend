<?php

namespace App\Support;

use App\Models\CreditTransaction;
use App\Models\User;
use App\Models\VerificationLog;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The only place a credit balance is allowed to move.
 *
 * Every change locks the user row, adjusts `credit_balance` and writes a
 * ledger entry inside one transaction, so a balance can never drift from its
 * history and two concurrent verifications cannot both spend the last credit.
 *
 * Nothing here ever trusts a client-supplied amount — prices come from config.
 */
class CreditLedger
{
    /** Thrown when a verifier cannot afford the request they are making. */
    public const INSUFFICIENT = 'INSUFFICIENT_CREDITS';

    /** Price of a check, in credits. */
    public static function priceOf(string $kind): int
    {
        return (int) config("acvr.credits.{$kind}", 1);
    }

    /** Only verifiers consume credits; staff accounts verify as part of their job. */
    public static function isBillable(?User $user): bool
    {
        return $user !== null && $user->role === 'verifier';
    }

    public static function balanceOf(?User $user): int
    {
        return (int) ($user->credit_balance ?? 0);
    }

    /**
     * Spend credits. Returns the ledger row, or null when the user is not
     * billable (staff). Throws when the balance is too low.
     */
    public static function charge(
        User $user,
        int $credits,
        string $description,
        ?VerificationLog $log = null
    ): ?CreditTransaction {
        if (!self::isBillable($user) || $credits <= 0) {
            return null;
        }

        return DB::transaction(function () use ($user, $credits, $description, $log) {
            // Lock first: without this two requests can read the same balance
            // and both pass the affordability check.
            $locked = User::whereKey($user->getKey())->lockForUpdate()->first();

            if (!$locked || $locked->credit_balance < $credits) {
                throw new RuntimeException(self::INSUFFICIENT);
            }

            $balance = $locked->credit_balance - $credits;
            $locked->forceFill(['credit_balance' => $balance])->save();
            $user->credit_balance = $balance;

            return CreditTransaction::create([
                'user_id' => $locked->id,
                'type' => 'charge',
                'amount' => -$credits,
                'balance_after' => $balance,
                'description' => $description,
                'verification_log_id' => $log?->id,
            ]);
        });
    }

    /**
     * Give credits back — used when a registrar could not find the record, so
     * the verifier paid for a result they never received.
     */
    public static function refund(
        User $user,
        int $credits,
        string $description,
        ?VerificationLog $log = null
    ): ?CreditTransaction {
        return self::add($user, $credits, 'refund', $description, $log);
    }

    /** Issue credits for an approved top-up. */
    public static function topUp(
        User $user,
        int $credits,
        string $description,
        ?int $topUpRequestId = null,
        ?int $actorId = null
    ): ?CreditTransaction {
        return self::add($user, $credits, 'topup', $description, null, $topUpRequestId, $actorId);
    }

    /** Super Admin correction, in either direction. */
    public static function adjust(User $user, int $credits, string $description, ?int $actorId = null): ?CreditTransaction
    {
        return self::add($user, $credits, 'adjustment', $description, null, null, $actorId);
    }

    /**
     * Refund a charge already made against this log, if one exists and has not
     * been refunded yet. Safe to call twice — the second call is a no-op.
     */
    public static function refundForLog(VerificationLog $log, string $description): ?CreditTransaction
    {
        $charge = CreditTransaction::where('verification_log_id', $log->id)
            ->where('type', 'charge')
            ->first();

        if (!$charge) {
            return null;
        }

        // The "already refunded?" check must run under the same lock as the
        // refund itself, or two simultaneous rejects both see "no refund yet"
        // and both pay out (reproduced by tests/concurrency.sh).
        return DB::transaction(function () use ($charge, $description, $log) {
            $user = User::whereKey($charge->user_id)->lockForUpdate()->first();

            if (!$user) {
                return null;
            }

            $alreadyRefunded = CreditTransaction::where('verification_log_id', $log->id)
                ->where('type', 'refund')
                ->exists();

            if ($alreadyRefunded) {
                return null;
            }

            return self::refund($user, abs($charge->amount), $description, $log);
        });
    }

    private static function add(
        User $user,
        int $credits,
        string $type,
        string $description,
        ?VerificationLog $log = null,
        ?int $topUpRequestId = null,
        ?int $actorId = null
    ): ?CreditTransaction {
        if ($credits === 0) {
            return null;
        }

        return DB::transaction(function () use ($user, $credits, $type, $description, $log, $topUpRequestId, $actorId) {
            $locked = User::whereKey($user->getKey())->lockForUpdate()->first();

            if (!$locked) {
                return null;
            }

            $before = (int) $locked->credit_balance;

            // Never let a correction drive a balance below zero.
            $balance = max($before + $credits, 0);
            $locked->forceFill(['credit_balance' => $balance])->save();
            $user->credit_balance = $balance;

            return CreditTransaction::create([
                'user_id' => $locked->id,
                'type' => $type,
                // The real delta, which differs from $credits when a negative
                // adjustment was clamped at zero.
                'amount' => $balance - $before,
                'balance_after' => $balance,
                'description' => $description,
                'verification_log_id' => $log?->id,
                'top_up_request_id' => $topUpRequestId,
                'created_by' => $actorId,
            ]);
        });
    }
}
