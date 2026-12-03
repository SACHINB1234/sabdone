<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class BusApiService
{
    public function cities(): array
    {
        return $this->request('GET', '/api/cities.json');
    }

    public function schedules(string $originId, string $destinationId, string $travelDate): array
    {
        validator([
            'origin' => $originId,
            'destination' => $destinationId,
            'date' => $travelDate,
        ], [
            'origin' => ['required', 'string', 'max:80'],
            'destination' => ['required', 'string', 'max:80', 'different:origin'],
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ])->validate();

        return $this->request(
            'GET',
            '/api/schedules/'.rawurlencode($originId).'/'.rawurlencode($destinationId).'/'.rawurlencode($travelDate).'.json',
        );
    }

    public function schedule(string $scheduleId): array
    {
        return $this->request('GET', '/api/schedule/'.rawurlencode($scheduleId).'.json');
    }

    public function holdSeat(string $scheduleId, array $bookingDetails): array
    {
        if (! isset($bookingDetails['book_ticket']['seat_details']['seat_detail'])
            || ! is_array($bookingDetails['book_ticket']['seat_details']['seat_detail'])
            || $bookingDetails['book_ticket']['seat_details']['seat_detail'] === []
            || count($bookingDetails['book_ticket']['seat_details']['seat_detail']) > 10) {
            throw new RuntimeException('Provide between one and ten selected bus seats to hold.');
        }

        return $this->request(
            'POST',
            '/api/tentative_booking/'.rawurlencode($scheduleId).'.json',
            $bookingDetails,
        );
    }

    public function confirmBooking(string $ticketNumber, array $bookingDetails = []): array
    {
        return $this->request(
            'POST',
            '/api/confirm_booking/'.rawurlencode($ticketNumber).'.json',
            $bookingDetails,
        );
    }

    public function cancelBooking(string $pnrNumber, string $seatNumbers): array
    {
        validator([
            'pnr_number' => $pnrNumber,
            'seat_numbers' => $seatNumbers,
        ], [
            'pnr_number' => ['required', 'string', 'max:80'],
            'seat_numbers' => ['required', 'string', 'max:200'],
        ])->validate();

        return $this->request('POST', '/api/cancel_booking.json', [
            'pnr_number' => $pnrNumber,
            'seat_numbers' => $seatNumbers,
        ]);
    }

    private function request(string $method, string $path, array $body = []): array
    {
        $config = config('services.travel.bus');
        $username = $config['username'] ?? $config['consumer_key'] ?? null;
        $password = $config['password'] ?? $config['consumer_secret'] ?? null;
        $config['username'] = $username;
        $config['password'] = $password;
        foreach (['base_url', 'username', 'password'] as $required) {
            if (! is_string($config[$required] ?? null) || trim($config[$required]) === '') {
                throw new RuntimeException('Bus supplier credentials and base URL are required.');
            }
        }
        if (! filter_var($config['base_url'], FILTER_VALIDATE_URL) || ! str_starts_with($config['base_url'], 'https://')) {
            throw new RuntimeException('Bus supplier base URL must be a valid HTTPS URL.');
        }

        try {
            $request = Http::acceptJson()
                ->withBasicAuth($config['username'], $config['password'])
                ->timeout(20);
            $response = $method === 'GET'
                ? $request->get(rtrim($config['base_url'], '/').$path)
                : $request->asJson()->post(rtrim($config['base_url'], '/').$path, $body);
        } catch (ConnectionException $exception) {
            report($exception);
            throw new RuntimeException('Bus supplier is temporarily unavailable.');
        }

        if (! $response->successful() || ! is_array($response->json())) {
            logger()->warning('Bus supplier request failed.', ['http_status' => $response->status(), 'path' => $path]);
            throw new RuntimeException('Bus supplier request failed. Please retry later.');
        }

        return $response->json();
    }
}
