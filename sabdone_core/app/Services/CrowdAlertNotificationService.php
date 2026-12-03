<?php

namespace App\Services;

use App\Models\CrowdAlert;
use App\Models\Destination;
use App\Models\User;
use App\Notifications\CrowdAlertNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CrowdAlertNotificationService
{
    public function broadcast(Destination $destination, string $level, string $message, ?User $actor = null): CrowdAlert
    {
        if (! in_array($level, ['low', 'moderate', 'high', 'heavy'], true)) {
            throw ValidationException::withMessages(['level' => 'Choose a supported crowd level.']);
        }

        return DB::transaction(function () use ($destination, $level, $message, $actor) {
            $destination->update(['current_crowd_level' => $level, 'crowd_alert_note' => $message]);
            $alert = CrowdAlert::create([
                'destination_id' => $destination->id,
                'created_by_user_id' => $actor?->id,
                'level' => $level,
                'message' => $message,
                'radius_km' => 25,
                'expires_at' => now()->addHours(6),
            ]);

            User::query()->whereHas('bookings', function ($query) use ($destination) {
                $query->where('destination_id', $destination->id)
                    ->whereIn('status', ['pending', 'confirmed']);
            })->each(function (User $user) use ($alert) {
                $user->notify(new CrowdAlertNotification($alert));
            });

            return $alert;
        });
    }
}
