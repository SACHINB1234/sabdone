<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\TempleSlot;
use Illuminate\Support\Facades\DB;

class BookingInventoryService
{
    public function __construct(private readonly HotelReservationService $hotelReservations) {}

    public function releaseAfterRefund(Booking $booking, bool $wasConfirmed): void
    {
        DB::transaction(function () use ($booking, $wasConfirmed): void {
            $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            $details = $locked->details ?? [];
            if (! empty($details['inventory_released_at'])) {
                return;
            }

            if ($locked->type === 'hotel') {
                $this->hotelReservations->releaseForBooking($locked);
            } elseif (
                $wasConfirmed
                && in_array($locked->type, ['vip_darshan', 'vvip_darshan', 'online_darshan'], true)
            ) {
                $slot = TempleSlot::query()->lockForUpdate()->find((int) ($details['slot_id'] ?? 0));
                if ($slot && $slot->booked_count > 0) {
                    $slot->decrement('booked_count');
                }
            }

            $details['inventory_released_at'] = now()->toIso8601String();
            $locked->update(['details' => $details]);
        });
    }
}
