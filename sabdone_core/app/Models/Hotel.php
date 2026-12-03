<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Hotel extends Model
{
    protected $fillable = [
        'destination_id', 'owner_user_id', 'onboarded_by_user_id', 'name', 'slug', 'address',
        'phone', 'image_url', 'kyc_document_path', 'approval_status', 'qc_remarks', 'waitlist_enabled',
    ];

    protected function casts(): array
    {
        return ['waitlist_enabled' => 'boolean'];
    }

    public function destination(): BelongsTo
    {
        return $this->belongsTo(Destination::class);
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(HotelRoom::class);
    }
}
