<?php

namespace App\Notifications;

use App\Models\CrowdAlert;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class CrowdAlertNotification extends Notification
{
    use Queueable;

    public function __construct(private readonly CrowdAlert $alert) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'crowd_alert',
            'destination_id' => $this->alert->destination_id,
            'level' => $this->alert->level,
            'message' => $this->alert->message,
            'expires_at' => $this->alert->expires_at?->toIso8601String(),
        ];
    }
}
