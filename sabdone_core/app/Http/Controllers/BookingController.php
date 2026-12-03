<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\TempleSlot;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BookingController extends Controller
{
    public function darshan(Request $request): RedirectResponse
    {
        $data = $request->validate(['slot_id' => ['required', 'integer', 'exists:temple_slots,id']]);

        DB::transaction(function () use ($data, $request) {
            $slot = TempleSlot::query()->whereKey($data['slot_id'])->lockForUpdate()->firstOrFail();
            abort_unless($slot->is_active && $slot->slot_date->isFuture(), 422, 'This darshan slot is not available.');
            abort_if($slot->booked_count >= $slot->quota, 422, 'This darshan slot is sold out.');

            Booking::create([
                'reference' => 'SD'.Str::upper(Str::random(10)),
                'user_id' => $request->user()->id,
                'destination_id' => $slot->destination_id,
                'type' => $slot->type,
                'status' => 'pending',
                'title' => $slot->label,
                'details' => ['slot_id' => $slot->id, 'slot_date' => $slot->slot_date->toDateString()],
                'base_fare' => $slot->price,
                'total_amount' => $slot->price,
                'travel_at' => $slot->slot_date->setTimeFromTimeString($slot->starts_at),
            ]);
        });

        return redirect()->route('account')->with(
            'status',
            'Your request is pending. It is not confirmed or quota-reserved until payment and availability are verified.',
        );
    }
}
