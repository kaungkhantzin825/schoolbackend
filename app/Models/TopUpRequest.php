<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A verifier's request to add credits, paid by bank transfer and confirmed by
 * a Super Admin. Credits are only issued on approval — never on submission.
 */
class TopUpRequest extends Model
{
    protected $fillable = [
        'user_id', 'credits', 'amount_mmk', 'method', 'reference', 'slip_url',
        'status', 'review_notes', 'reviewed_by', 'reviewed_at',
        'invoice_no', 'payment_code', 'gateway_ref', 'bank_ref', 'gateway_status',
        'gateway_message', 'paid_at',
    ];

    protected $casts = [
        'credits' => 'integer',
        'amount_mmk' => 'integer',
        'reviewed_at' => 'datetime',
        'paid_at' => 'datetime',
    ];

    public function isGateway(): bool
    {
        return $this->method === 'octoverse';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
