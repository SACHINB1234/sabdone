<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Booking extends Model
{
    protected $fillable = [
        'reference', 'user_id', 'destination_id', 'type', 'status', 'pnr', 'title', 'details',
        'base_fare', 'taxes', 'discount', 'total_amount', 'currency', 'travel_at',
    ];

    protected function casts(): array
    {
        return ['details' => 'array', 'travel_at' => 'datetime', 'base_fare' => 'decimal:2',
            'taxes' => 'decimal:2', 'discount' => 'decimal:2', 'total_amount' => 'decimal:2'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function destination(): BelongsTo
    {
        return $this->belongsTo(Destination::class);
    }

    public function qrPass(): HasOne
    {
        return $this->hasOne(QrPass::class);
    }

    public function paymentTransactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class);
    }

    public function hotelReservation(): HasOne
    {
        return $this->hasOne(HotelRoomReservation::class);
    }
}
