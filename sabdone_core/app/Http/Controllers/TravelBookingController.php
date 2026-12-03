<?php

namespace App\Http\Controllers;

use App\Jobs\FulfillTravelBookingJob;
use App\Models\Booking;
use App\Services\TravelBookingService;
use App\Services\TravelTicketPdfService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class TravelBookingController extends Controller
{
    public function retry(Request $request, Booking $booking): RedirectResponse
    {
        abort_unless($booking->user_id === $request->user()->id, 404);
        abort_unless(
            $booking->status === 'pnr_pending'
                && ($booking->details['fulfillment_status'] ?? null) === 'waiting_for_credentials',
            409,
            'Only supplier requests waiting for credentials can be retried automatically.',
        );

        FulfillTravelBookingJob::dispatch($booking->id);

        return back()->with('status', 'Supplier ticketing retry queued.');
    }

    public function store(Request $request, TravelBookingService $travelBookings): RedirectResponse
    {
        $provider = $request->input('provider');
        $data = match ($provider) {
            'flight' => $request->validate([
                'provider' => ['required', 'in:flight'],
                'offer_json' => ['required', 'string', 'max:60000', 'json'],
                'first_name' => ['required', 'string', 'max:60'],
                'last_name' => ['required', 'string', 'max:60'],
                'date_of_birth' => ['required', 'date_format:Y-m-d', 'before:today'],
                'gender' => ['required', 'in:MALE,FEMALE'],
                'country_calling_code' => ['required', 'digits_between:1,4'],
                'phone' => ['required', 'digits_between:7,15'],
                'email' => ['required', 'email', 'max:255'],
            ]),
            'rail' => $request->validate([
                'provider' => ['required', 'in:rail'],
                'train_number' => ['required', 'string', 'max:20'],
                'train_name' => ['required', 'string', 'max:120'],
                'source' => ['required', 'string', 'max:20'],
                'destination' => ['required', 'string', 'max:20', 'different:source'],
                'journey_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
                'quota' => ['required', 'string', 'max:20'],
                'class_code' => ['required', 'string', 'max:20'],
                'boarding_station' => ['required', 'string', 'max:20'],
                'mobile' => ['required', 'digits_between:7,15'],
                'email' => ['required', 'email', 'max:255'],
                'passengers' => ['required', 'array', 'min:1', 'max:6'],
                'passengers.*.name' => ['required', 'string', 'max:120'],
                'passengers.*.age' => ['required', 'integer', 'min:1', 'max:120'],
                'passengers.*.gender' => ['required', 'in:M,F,O'],
                'passengers.*.berth_preference' => ['nullable', 'string', 'max:8'],
            ]),
            'bus' => $request->validate([
                'provider' => ['required', 'in:bus'],
                'schedule_id' => ['required', 'string', 'max:80'],
                'operator_name' => ['required', 'string', 'max:120'],
                'travel_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
                'seat_no' => ['required', 'string', 'max:20'],
                'title' => ['required', 'in:Mr,Ms,Mrs'],
                'passenger_name' => ['required', 'string', 'max:120'],
                'age' => ['required', 'integer', 'min:1', 'max:120'],
                'mobile' => ['required', 'digits_between:7,15'],
                'email' => ['required', 'email', 'max:255'],
                'boarding_stage' => ['required', 'integer', 'min:1'],
                'drop_stage' => ['required', 'integer', 'min:1'],
            ]),
            default => abort(422, 'Select a supported travel provider.'),
        };

        try {
            $booking = match ($provider) {
                'flight' => $travelBookings->createFlightBooking($request->user()->id, $data),
                'rail' => $travelBookings->createRailBooking($request->user()->id, $data),
                'bus' => $travelBookings->createBusBooking($request->user()->id, $data),
            };
        } catch (RuntimeException|\JsonException $exception) {
            return back()->withErrors(['travel' => $exception->getMessage()])->withInput();
        }

        return redirect()->route('account')->with(
            'status',
            $provider === 'bus'
                ? 'Seat held by the supplier. Complete payment before the hold expires.'
                : 'Supplier fare confirmed. Complete payment to request ticketing.',
        );
    }

    public function ticket(
        Request $request,
        Booking $booking,
        TravelTicketPdfService $tickets,
    ): Response {
        abort_unless($booking->user_id === $request->user()->id, 404);
        abort_unless(
            in_array($booking->type, ['flight', 'rail', 'bus'], true)
                && $booking->status === 'confirmed'
                && is_string($booking->pnr)
                && $booking->pnr !== '',
            404,
        );

        return response($tickets->render($booking), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="sabdone-ticket-'.$booking->reference.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
