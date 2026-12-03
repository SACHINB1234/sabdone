<?php

namespace App\Http\Controllers;

use App\Services\HotelReservationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

class HotelReservationController extends Controller
{
    public function store(Request $request, HotelReservationService $reservations): RedirectResponse
    {
        $validated = $request->validate([
            'room_id' => ['required', 'integer', 'exists:hotel_rooms,id'],
            'check_in' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'check_out' => ['required', 'date_format:Y-m-d', 'after:check_in'],
            'guests' => ['required', 'integer', 'min:1', 'max:16'],
            'quantity' => ['required', 'integer', 'min:1', 'max:20'],
        ]);

        try {
            $booking = $reservations->reserve(
                $request->user()->id,
                $validated['room_id'],
                $validated['check_in'],
                $validated['check_out'],
                $validated['guests'],
                $validated['quantity'],
            );
        } catch (RuntimeException $exception) {
            return back()->withErrors(['reservation' => $exception->getMessage()])->withInput();
        }

        return redirect()->route('account')->with('status', 'Room held for 20 minutes. Complete payment to confirm your stay.');
    }
}
