<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PromoCode extends Model
{
    protected $fillable = [
        'code', 'description', 'discount_amount', 'max_redemptions', 'redemption_count',
        'minimum_order', 'starts_at', 'expires_at', 'is_active',
    ];

    protected function casts(): array
    {
        return ['discount_amount' => 'decimal:2', 'minimum_order' => 'decimal:2',
            'starts_at' => 'datetime', 'expires_at' => 'datetime', 'is_active' => 'boolean'];
    }
}
