<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TempleEmployee extends Model
{
    protected $fillable = ['destination_id', 'user_id', 'name', 'role', 'phone', 'monthly_salary', 'is_active'];

    protected function casts(): array
    {
        return ['monthly_salary' => 'decimal:2', 'is_active' => 'boolean'];
    }

    public function destination(): BelongsTo
    {
        return $this->belongsTo(Destination::class);
    }
}
