<?php

namespace App\Services;

use App\Models\Booking;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class TravelBookingService
{
    public function __construct(
        private readonly FlightApiService $flights,
        private readonly IrctcRailService $rail,
        private readonly BusApiService $bus,
    ) {}

    public function createFlightBooking(int $userId, array $data): Booking
    {
        $offer = json_decode($data['offer_json'], true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($offer)) {
            throw new RuntimeException('The selected flight offer is invalid. Search again.');
        }

        $traveler = [
            'id' => '1',
            'dateOfBirth' => $data['date_of_birth'],
            'name' => [
                'firstName' => Str::upper($data['first_name']),
                'lastName' => Str::upper($data['last_name']),
            ],
            'gender' => $data['gender'],
            'contact' => [
                'emailAddress' => $data['email'],
                'phones' => [[
                    'deviceType' => 'MOBILE',
                    'countryCallingCode' => $data['country_calling_code'],
                    'number' => $data['phone'],
                ]],
            ],
        ];

        $response = $this->flights->confirmPrice($offer);
        $pricedOffer = $response['data']['flightOffers'][0] ?? null;
        if (! is_array($pricedOffer) || ! is_numeric($pricedOffer['price']['total'] ?? null)) {
            throw new RuntimeException('The flight supplier did not return a confirmed fare. Please search again.');
        }
        $currency = $pricedOffer['price']['currency'] ?? $offer['price']['currency'] ?? null;
        if ($currency !== 'INR') {
            throw new RuntimeException('Only INR flight fares are currently supported for checkout.');
        }
        $amount = $this->validAmount($pricedOffer['price']['total']);

        return $this->createPending($userId, 'flight', $this->flightTitle($pricedOffer), $amount, [
            'provider' => 'flight',
            'priced_offer' => $pricedOffer,
            'travelers' => [$traveler],
        ], $pricedOffer['itineraries'][0]['segments'][0]['departure']['at'] ?? null);
    }

    public function createRailBooking(int $userId, array $data): Booking
    {
        $passengers = [];
        foreach ($data['passengers'] as $index => $passenger) {
            $passengers[] = [
                'name' => trim($passenger['name']),
                'age' => (int) $passenger['age'],
                'gender' => $passenger['gender'],
                'berthPreference' => $passenger['berth_preference'] ?? null,
            ];
        }
        $criteria = [
            'trainNumber' => $data['train_number'],
            'journeyDate' => $data['journey_date'],
            'source' => Str::upper($data['source']),
            'destination' => Str::upper($data['destination']),
            'classCode' => $data['class_code'],
            'quota' => $data['quota'],
        ];
        $availability = $this->rail->availability($criteria);
        if (
            ($availability['status'] ?? null) !== 'AVAILABLE'
            || ! is_string($availability['fareLockToken'] ?? null)
            || $availability['fareLockToken'] === ''
            || ! is_numeric($availability['totalFare'] ?? null)
        ) {
            throw new RuntimeException('The rail provider could not lock this fare. Please choose another train.');
        }

        $amount = $this->validAmount($availability['totalFare']);
        $request = [
            'fareLockToken' => $availability['fareLockToken'],
            'clientRefId' => 'SBD_RAIL_'.Str::upper(Str::random(16)),
            'boardingStation' => Str::upper($data['boarding_station']),
            'mobile' => $data['mobile'],
            'email' => $data['email'],
            'passengers' => $passengers,
        ];
        $trainName = trim($data['train_name']);

        return $this->createPending(
            $userId,
            'rail',
            $data['train_number'].' · '.$trainName,
            $amount,
            ['provider' => 'rail', 'request' => $request, 'availability' => $availability, 'criteria' => $criteria],
            $data['journey_date'],
        );
    }

    public function createBusBooking(int $userId, array $data): Booking
    {
        $schedule = $this->bus->schedule($data['schedule_id']);
        $scheduleData = $schedule['result'] ?? null;
        if (! is_array($scheduleData) || ! is_array($scheduleData['seat_layout'] ?? null)) {
            throw new RuntimeException('The bus provider did not return a seat map. Please choose another service.');
        }
        $seat = collect($scheduleData['seat_layout'])->first(
            fn ($candidate) => ($candidate['seat_no'] ?? null) === $data['seat_no'],
        );
        if (! is_array($seat) || ! ($seat['is_available'] ?? false) || ! is_numeric($seat['fare'] ?? null)) {
            throw new RuntimeException('That bus seat is no longer available. Please select another seat.');
        }

        $fare = $this->validAmount($seat['total_fare'] ?? $seat['fare']);
        $passenger = [
            'seat_no' => $data['seat_no'],
            'fare' => number_format((float) $seat['fare'], 2, '.', ''),
            'title' => $data['title'],
            'name' => trim($data['passenger_name']),
            'age' => (string) $data['age'],
        ];
        $holdRequest = [
            'book_ticket' => [
                'seat_details' => ['seat_detail' => [$passenger]],
                'contact_detail' => [
                    'mobile_number' => $data['mobile'],
                    'email' => $data['email'],
                ],
                'boarding_at' => (int) $data['boarding_stage'],
                'drop_off' => (int) $data['drop_stage'],
            ],
        ];
        $hold = $this->bus->holdSeat($data['schedule_id'], $holdRequest);
        $ticketDetails = $hold['result']['ticket_details'] ?? null;
        if (
            ! is_array($ticketDetails)
            || ! is_string($ticketDetails['pnr_number'] ?? null)
            || ! is_numeric($ticketDetails['total_fare'] ?? null)
        ) {
            throw new RuntimeException('The bus provider did not confirm a seat hold. Please choose another seat.');
        }

        $totalFare = $this->validAmount($ticketDetails['total_fare']);
        $holdExpiry = now()->addSeconds(max(0, (int) ($ticketDetails['hold_expires_in_seconds'] ?? 0)));
        if (! $holdExpiry->isFuture()) {
            throw new RuntimeException('The bus seat hold expired. Please select the seat again.');
        }

        return $this->createPending(
            $userId,
            'bus',
            ($data['operator_name'] ?? 'Bus').' · seat '.$data['seat_no'],
            $totalFare,
            [
                'provider' => 'bus',
                'schedule_id' => $data['schedule_id'],
                'pnr' => $ticketDetails['pnr_number'],
                'blocking_reference' => $ticketDetails['blocking_reference'] ?? null,
                'hold_expires_at' => $holdExpiry->toIso8601String(),
                'passenger_name' => trim($data['passenger_name']),
                'seat_numbers' => [$data['seat_no']],
                'travel_date' => $data['travel_date'],
                'confirm_request' => [],
                'hold_total_fare' => number_format($totalFare, 2, '.', ''),
            ],
            $data['travel_date'],
        );
    }

    public function holdIsValid(Booking $booking): bool
    {
        if ($booking->type !== 'bus') {
            return true;
        }
        $expiresAt = $booking->details['hold_expires_at'] ?? null;

        return is_string($expiresAt) && now()->lt($expiresAt);
    }

    private function createPending(
        int $userId,
        string $type,
        string $title,
        string $amount,
        array $details,
        ?string $travelAt,
    ): Booking {
        return DB::transaction(fn () => Booking::create([
            'reference' => 'SD'.Str::upper(Str::random(10)),
            'user_id' => $userId,
            'type' => $type,
            'status' => 'pending',
            'title' => $title,
            'details' => $details,
            'base_fare' => $amount,
            'total_amount' => $amount,
            'currency' => 'INR',
            'travel_at' => $travelAt,
        ]));
    }

    private function validAmount(mixed $value): string
    {
        if (! is_numeric($value) || (float) $value < 1 || (float) $value > 10000000) {
            throw new RuntimeException('The provider returned an invalid fare.');
        }

        return number_format((float) $value, 2, '.', '');
    }

    private function flightTitle(array $offer): string
    {
        $segment = $offer['itineraries'][0]['segments'][0] ?? [];
        $from = $segment['departure']['iataCode'] ?? 'Flight';
        $to = $segment['arrival']['iataCode'] ?? '';
        $carrier = $segment['carrierCode'] ?? '';
        $number = $segment['number'] ?? '';

        return trim($from.' → '.$to.' · '.$carrier.$number);
    }
}
