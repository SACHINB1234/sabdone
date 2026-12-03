<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HotelRoom extends Model
{
    protected $fillable = ['hotel_id', 'name', 'capacity', 'inventory', 'total_rooms', 'price_per_night', 'is_sold_out'];

    protected static function booted(): void
    {
        static::saving(function (HotelRoom $room): void {
            if ($room->isDirty('inventory') && ! $room->isDirty('total_rooms')) {
                $room->total_rooms = $room->inventory;
            } elseif (! $room->exists && $room->total_rooms === null) {
                $room->total_rooms = $room->inventory;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'total_rooms' => 'integer',
            'inventory' => 'integer',
            'price_per_night' => 'decimal:2',
            'is_sold_out' => 'boolean',
        ];
    }

    public function hotel(): BelongsTo
    {
        return $this->belongsTo(Hotel::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(HotelRoomReservation::class);
    }
}
