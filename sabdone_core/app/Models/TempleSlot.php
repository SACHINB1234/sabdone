<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TempleSlot extends Model
{
    protected $fillable = [
        'destination_id', 'type', 'label', 'slot_date', 'starts_at', 'ends_at',
        'quota', 'booked_count', 'price', 'stream_url', 'is_active',
    ];

    protected function casts(): array
    {
        return ['slot_date' => 'date', 'price' => 'decimal:2', 'is_active' => 'boolean', 'stream_url' => 'encrypted'];
    }

    public function destination(): BelongsTo
    {
        return $this->belongsTo(Destination::class);
    }
}
