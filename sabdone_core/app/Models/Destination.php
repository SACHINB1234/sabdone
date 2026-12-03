<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Destination extends Model
{
    protected $fillable = [
        'name', 'slug', 'category', 'biography', 'image_url', 'latitude', 'longitude',
        'nearest_airport_code', 'nearest_railway_code', 'priority_rank', 'badge_text',
        'current_crowd_level', 'crowd_alert_note', 'is_published',
    ];

    protected function casts(): array
    {
        return ['latitude' => 'decimal:7', 'longitude' => 'decimal:7', 'is_published' => 'boolean'];
    }

    public function nearby(): HasMany
    {
        return $this->hasMany(DestinationNearby::class);
    }

    public function hotels(): HasMany
    {
        return $this->hasMany(Hotel::class);
    }

    public function slots(): HasMany
    {
        return $this->hasMany(TempleSlot::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }
}
