<?php

namespace App\Services;

use App\Models\Hotel;
use Illuminate\Database\Eloquent\Collection;

class HotelInventoryService
{
    public function search(
        ?string $query = null,
        int $guests = 1,
        ?string $checkIn = null,
        ?string $checkOut = null,
    ): Collection {
        $availableRooms = function ($rooms) use ($guests, $checkIn, $checkOut): void {
            $rooms
                ->where('is_sold_out', false)
                ->where('total_rooms', '>', 0)
                ->where('capacity', '>=', $guests);

            if ($checkIn && $checkOut) {
                $rooms->whereRaw(
                    'total_rooms > COALESCE((
                        SELECT SUM(reservation.quantity)
                        FROM hotel_room_reservations AS reservation
                        WHERE reservation.hotel_room_id = hotel_rooms.id
                          AND DATE(reservation.check_in) < DATE(?)
                          AND DATE(reservation.check_out) > DATE(?)
                          AND (
                            reservation.status = ?
                            OR (reservation.status = ? AND reservation.hold_expires_at > ?)
                          )
                    ), 0)',
                    [$checkOut, $checkIn, 'confirmed', 'pending', now()],
                )->withSum([
                    'reservations as reserved_rooms' => fn ($reservations) => $reservations
                        ->whereDate('check_in', '<', $checkOut)
                        ->whereDate('check_out', '>', $checkIn)
                        ->where(fn ($active) => $active->where('status', 'confirmed')
                            ->orWhere(fn ($held) => $held->where('status', 'pending')
                                ->where('hold_expires_at', '>', now()))),
                ], 'quantity');
            }

            $rooms->orderBy('price_per_night');
        };

        return Hotel::query()
            ->where('approval_status', 'approved')
            ->whereHas('rooms', $availableRooms)
            ->with(['destination', 'rooms' => $availableRooms])
            ->when($query !== null && trim($query) !== '', function ($hotels) use ($query): void {
                $term = '%'.addcslashes(trim($query), '%_\\').'%';
                $hotels->where(function ($matches) use ($term): void {
                    $matches->where('name', 'like', $term)
                        ->orWhereHas('destination', fn ($destination) => $destination->where('name', 'like', $term));
                });
            })
            ->orderBy('name')
            ->limit(30)
            ->get();
    }
}
