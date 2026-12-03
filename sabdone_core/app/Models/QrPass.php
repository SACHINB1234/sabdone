<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QrPass extends Model
{
    protected $fillable = [
        'booking_id', 'token_hash', 'token_encrypted', 'is_used', 'scanned_at',
        'scanned_by_user_id', 'kiosk_device_id',
    ];

    protected function casts(): array
    {
        return ['is_used' => 'boolean', 'scanned_at' => 'datetime'];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }
}
