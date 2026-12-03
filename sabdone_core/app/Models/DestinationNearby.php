<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DestinationNearby extends Model
{
    protected $table = 'destination_nearby';

    protected $fillable = ['destination_id', 'name', 'category', 'distance_km'];

    protected function casts(): array
    {
        return ['distance_km' => 'decimal:2'];
    }

    public function destination(): BelongsTo
    {
        return $this->belongsTo(Destination::class);
    }
}
