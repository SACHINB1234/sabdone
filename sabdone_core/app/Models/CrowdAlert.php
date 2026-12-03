<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrowdAlert extends Model
{
    protected $table = 'crowd_alerts_log';

    protected $fillable = ['destination_id', 'created_by_user_id', 'level', 'message', 'radius_km', 'expires_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'radius_km' => 'decimal:2'];
    }

    public function destination(): BelongsTo
    {
        return $this->belongsTo(Destination::class);
    }
}
