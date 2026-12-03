<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\HotelRoom;
use App\Models\HotelRoomReservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class HotelReservationService
{
    public function reserve(int $userId, int $roomId, string $checkIn, string $checkOut, int $guests, int $quantity = 1): Booking
    {
        $validated = validator([
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'guests' => $guests,
            'quantity' => $quantity,
        ], [
            'check_in' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'check_out' => ['required', 'date_format:Y-m-d', 'after:check_in'],
            'guests' => ['required', 'integer', 'min:1', 'max:16'],
            'quantity' => ['required', 'integer', 'min:1', 'max:20'],
        ])->validate();

        return DB::transaction(function () use ($userId, $roomId, $validated): Booking {
            $room = HotelRoom::query()->with('hotel')->lockForUpdate()->findOrFail($roomId);
            if ($room->hotel->approval_status !== 'approved' || $room->is_sold_out) {
                throw new RuntimeException('This room is not currently bookable.');
            }
            if ($room->capacity * $validated['quantity'] < $validated['guests']) {
                throw new RuntimeException('The selected rooms cannot accommodate the requested guests.');
            }

            $inUse = $this->activeReservationQuery($room->id, $validated['check_in'], $validated['check_out'])->sum('quantity');
            if ((int) $inUse + $validated['quantity'] > $room->total_rooms) {
                throw new RuntimeException('Not enough rooms are available for those dates.');
            }

            $checkInDate = CarbonImmutable::createFromFormat('Y-m-d', $validated['check_in']);
            $checkOutDate = CarbonImmutable::createFromFormat('Y-m-d', $validated['check_out']);
            $nights = $checkInDate->diffInDays($checkOutDate);
            $total = (float) $room->price_per_night * $nights * $validated['quantity'];
            $booking = Booking::create([
                'reference' => 'SD'.Str::upper(Str::random(10)),
                'user_id' => $userId,
                'destination_id' => $room->hotel->destination_id,
                'type' => 'hotel',
                'status' => 'pending',
                'title' => $room->hotel->name.' · '.$room->name,
                'details' => [
                    'hotel_id' => $room->hotel_id,
                    'room_id' => $room->id,
                    'check_in' => $validated['check_in'],
                    'check_out' => $validated['check_out'],
                    'guests' => $validated['guests'],
                    'quantity' => $validated['quantity'],
                    'nights' => $nights,
                ],
                'base_fare' => number_format($total, 2, '.', ''),
                'total_amount' => number_format($total, 2, '.', ''),
                'travel_at' => $checkInDate,
            ]);

            HotelRoomReservation::create([
                'booking_id' => $booking->id,
                'hotel_room_id' => $room->id,
                'check_in' => $validated['check_in'],
                'check_out' => $validated['check_out'],
                'guests' => $validated['guests'],
                'quantity' => $validated['quantity'],
                'status' => 'pending',
                'hold_expires_at' => now()->addMinutes(20),
            ]);

            return $booking;
        });
    }

    public function confirmForBooking(Booking $booking): bool
    {
        if ($booking->type !== 'hotel') {
            return true;
        }

        $reservation = HotelRoomReservation::query()->where('booking_id', $booking->id)->lockForUpdate()->first();
        if (! $reservation || in_array($reservation->status, ['cancelled', 'rejected'], true)) {
            return false;
        }
        if ($reservation->status === 'confirmed') {
            return true;
        }

        $room = HotelRoom::query()->lockForUpdate()->find($reservation->hotel_room_id);
        if (! $room || $room->is_sold_out) {
            return false;
        }

        $inUse = $this->activeReservationQuery(
            $room->id,
            $reservation->check_in->toDateString(),
            $reservation->check_out->toDateString(),
            $reservation->id,
        )->sum('quantity');
        if ((int) $inUse + $reservation->quantity > $room->total_rooms) {
            return false;
        }

        $reservation->update(['status' => 'confirmed', 'hold_expires_at' => null]);

        return true;
    }

    public function releaseForBooking(Booking $booking, string $status = 'cancelled'): void
    {
        $booking->hotelReservation()->lockForUpdate()->first()?->update([
            'status' => $status,
            'hold_expires_at' => null,
        ]);
    }

    private function activeReservationQuery(
        int $roomId,
        string $checkIn,
        string $checkOut,
        ?int $exceptReservationId = null,
    ) {
        return HotelRoomReservation::query()
            ->where('hotel_room_id', $roomId)
            ->whereDate('check_in', '<', $checkOut)
            ->whereDate('check_out', '>', $checkIn)
            ->where(fn ($active) => $active->where('status', 'confirmed')
                ->orWhere(fn ($held) => $held->where('status', 'pending')->where('hold_expires_at', '>', now())))
            ->when($exceptReservationId, fn ($query) => $query->where('id', '<>', $exceptReservationId));
    }
}
