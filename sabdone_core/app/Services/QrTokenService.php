<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\QrPass;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class QrTokenService
{
    public function issue(Booking $booking): string
    {
        $existing = $booking->qrPass()->first();
        if ($existing) {
            if (! $existing->token_encrypted) {
                throw new \RuntimeException('This QR pass predates encrypted token storage and must be reissued by an administrator.');
            }

            return Crypt::decryptString($existing->token_encrypted);
        }

        $token = Str::random(64);
        $booking->qrPass()->create([
            'token_hash' => hash('sha256', $token),
            'token_encrypted' => Crypt::encryptString($token),
        ]);

        return $token;
    }

    public function consume(string $token, int $scannerId, ?string $deviceId = null): array
    {
        return DB::transaction(function () use ($token, $scannerId, $deviceId) {
            $pass = QrPass::query()
                ->where('token_hash', hash('sha256', $token))
                ->lockForUpdate()
                ->first();

            if (! $pass || $pass->is_used || $pass->booking?->status !== 'confirmed') {
                return ['valid' => false, 'reason' => $pass?->is_used ? 'already_scanned' : 'invalid'];
            }

            $pass->update([
                'is_used' => true,
                'scanned_at' => now(),
                'scanned_by_user_id' => $scannerId,
                'kiosk_device_id' => $deviceId,
            ]);

            return ['valid' => true, 'reason' => 'allowed', 'booking_reference' => $pass->booking->reference];
        });
    }
}
