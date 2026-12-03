<?php

namespace App\Http\Controllers;

use App\Models\ArziRequest;
use App\Models\Booking;
use App\Models\Destination;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ArziController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'destination_id' => ['required', 'exists:destinations,id'],
            'devotee_name' => ['required', 'string', 'max:160'],
            'prayer_text' => ['required', 'string', 'max:3000'],
        ]);

        DB::transaction(function () use ($request, $data) {
            $destination = Destination::query()
                ->where('is_published', true)
                ->findOrFail($data['destination_id']);
            $booking = Booking::create([
                'reference' => 'SD'.Str::upper(Str::random(10)),
                'user_id' => $request->user()->id,
                'destination_id' => $destination->id,
                'type' => 'arzi',
                'status' => 'pending',
                'title' => 'Online Arzi · '.$destination->name,
                'details' => ['devotee_name' => $data['devotee_name']],
                'total_amount' => 0,
            ]);
            ArziRequest::create([
                'booking_id' => $booking->id,
                'user_id' => $request->user()->id,
                'destination_id' => $destination->id,
                'devotee_name' => $data['devotee_name'],
                'prayer_text' => $data['prayer_text'],
                'status' => 'received',
            ]);
        });

        return redirect()->route('account')->with('status', 'Your Arzi request has been received.');
    }

    public function advance(Request $request, ArziRequest $arzi): RedirectResponse
    {
        abort_unless(
            $request->user()->role === 'super_admin' || (int) $request->user()->parent_entity_id === $arzi->destination_id,
            403,
        );
        $data = $request->validate([
            'status' => ['required', 'in:offered_at_sanctum,prasad_dispatched,delivered'],
            'prasad_tracking_number' => ['nullable', 'string', 'max:120'],
        ]);
        $transitions = [
            'received' => 'offered_at_sanctum',
            'offered_at_sanctum' => 'prasad_dispatched',
            'prasad_dispatched' => 'delivered',
        ];

        DB::transaction(function () use ($arzi, $data, $transitions) {
            $request = ArziRequest::query()->lockForUpdate()->findOrFail($arzi->id);
            if (($transitions[$request->status] ?? null) !== $data['status']) {
                throw ValidationException::withMessages(['status' => 'Arzi requests must move through each fulfillment stage in order.']);
            }
            if ($data['status'] === 'prasad_dispatched' && empty($data['prasad_tracking_number'])) {
                throw ValidationException::withMessages(['prasad_tracking_number' => 'Add the shipment tracking number before dispatch.']);
            }

            $timestamps = match ($data['status']) {
                'offered_at_sanctum' => ['offered_at_sanctum' => now()],
                'prasad_dispatched' => ['prasad_dispatched_at' => now(), 'prasad_tracking_number' => $data['prasad_tracking_number']],
                'delivered' => ['delivered_at' => now()],
            };
            $request->update(['status' => $data['status']] + $timestamps);
        });

        return back()->with('status', 'Arzi fulfillment status updated.');
    }
}
