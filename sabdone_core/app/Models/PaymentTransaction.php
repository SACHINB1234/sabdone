<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentTransaction extends Model
{
    protected $fillable = [
        'booking_id', 'user_id', 'provider', 'merchant_reference', 'provider_order_id',
        'provider_payment_id', 'provider_refund_id', 'amount_minor', 'refunded_amount_minor',
        'currency', 'status', 'payment_method', 'metadata', 'failure_reason', 'captured_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'refunded_amount_minor' => 'integer',
            'metadata' => 'array',
            'captured_at' => 'datetime',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
