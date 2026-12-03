<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentGateway extends Model
{
    protected $fillable = ['provider', 'is_active', 'is_configured', 'public_settings'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'is_configured' => 'boolean', 'public_settings' => 'array'];
    }
}
