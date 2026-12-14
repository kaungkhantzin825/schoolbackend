<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One paid (or not yet paid) verification request. */
class VerificationOrder extends Model
{
    protected $fillable = [
        'user_id', 'invoice_no', 'kind', 'amount_mmk', 'payload', 'status',
        'verification_log_id', 'payment_code', 'gateway_ref', 'bank_ref',
        'gateway_status', 'gateway_message', 'paid_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'amount_mmk' => 'integer',
        'paid_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function log(): BelongsTo
    {
        return $this->belongsTo(VerificationLog::class, 'verification_log_id');
    }
}
