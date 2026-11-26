<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One movement of credits. Written only by CreditLedger, never directly —
 * every row carries the balance it produced so the history is auditable
 * without replaying the whole ledger.
 */
class CreditTransaction extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id', 'type', 'amount', 'balance_after', 'description',
        'verification_log_id', 'top_up_request_id', 'created_by',
    ];

    protected $casts = [
        'amount' => 'integer',
        'balance_after' => 'integer',
        'created_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function verificationLog(): BelongsTo
    {
        return $this->belongsTo(VerificationLog::class);
    }

    public function getTypeLabelAttribute(): string
    {
        return match ($this->type) {
            'topup'      => 'Top-up',
            'charge'     => 'Verification charge',
            'refund'     => 'Refund',
            'adjustment' => 'Manual adjustment',
            default      => ucfirst((string) $this->type),
        };
    }
}
