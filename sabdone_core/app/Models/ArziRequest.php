<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ArziRequest extends Model
{
    protected $fillable = [
        'booking_id', 'user_id', 'destination_id', 'devotee_name', 'prayer_text',
        'status', 'prasad_tracking_number', 'offered_at_sanctum', 'prasad_dispatched_at', 'delivered_at',
    ];

    protected function casts(): array
    {
        return ['offered_at_sanctum' => 'datetime', 'prasad_dispatched_at' => 'datetime', 'delivered_at' => 'datetime'];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function destination(): BelongsTo
    {
        return $this->belongsTo(Destination::class);
    }
}
