<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $attributes = [
        'role' => 'customer',
        'is_active' => true,
    ];

    public const ROLES = [
        'super_admin', 'admin', 'cms', 'seo', 'qc', 'bdm', 'zonal_officer',
        'hotel_owner', 'temple_admin', 'gate_scanner', 'support_agent', 'customer',
    ];

    protected $fillable = [
        'name', 'email', 'phone', 'firebase_uid', 'role', 'parent_entity_id',
        'zone_id', 'fcm_device_token', 'password', 'is_active', 'phone_verified_at',
    ];

    protected $hidden = ['password', 'remember_token', 'firebase_uid', 'fcm_device_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function wallet(): HasOne
    {
        return $this->hasOne(Wallet::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class);
    }
}
