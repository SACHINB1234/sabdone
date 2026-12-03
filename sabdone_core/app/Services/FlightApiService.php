<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class FlightApiService
{
    public function search(array $criteria): array
    {
        $validated = validator($criteria, [
            'originLocationCode' => ['required', 'alpha', 'size:3'],
            'destinationLocationCode' => ['required', 'alpha', 'size:3', 'different:originLocationCode'],
            'departureDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'adults' => ['required', 'integer', 'min:1', 'max:9'],
            'returnDate' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:departureDate'],
            'currencyCode' => ['nullable', 'string', 'size:3'],
            'max' => ['nullable', 'integer', 'min:1', 'max:50'],
        ])->validate();

        return $this->request('GET', '/v2/shopping/flight-offers', $validated);
    }

    public function confirmPrice(array $flightOffer): array
    {
        return $this->request('POST', '/v1/shopping/flight-offers/pricing', [
            'data' => [
                'type' => 'flight-offers-pricing',
                'flightOffers' => [$flightOffer],
            ],
        ]);
    }

    public function createOrder(array $pricedOffer, array $travelers): array
    {
        if ($travelers === []) {
            throw new RuntimeException('At least one validated traveler is required to create a flight order.');
        }

        return $this->request('POST', '/v1/booking/flight-orders', [
            'data' => [
                'type' => 'flight-order',
                'flightOffers' => [$pricedOffer],
                'travelers' => $travelers,
            ],
        ]);
    }

    public function cancelOrder(string $flightOrderId): array
    {
        validator(['flight_order_id' => $flightOrderId], [
            'flight_order_id' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9._~-]+$/'],
        ])->validate();

        return $this->request('DELETE', '/v1/booking/flight-orders/'.rawurlencode($flightOrderId), []);
    }

    private function request(string $method, string $path, array $payload): array
    {
        $config = config('services.travel.flight');
        $baseUrl = $config['base_url'] ?? null;
        if (
            ! is_string($baseUrl) || ! filter_var($baseUrl, FILTER_VALIDATE_URL) || ! str_starts_with($baseUrl, 'https://')
            || ! is_string($config['api_key'] ?? null) || trim($config['api_key']) === ''
            || ! is_string($config['api_secret'] ?? null) || trim($config['api_secret']) === ''
        ) {
            throw new RuntimeException('Amadeus flight API credentials and a valid base URL are required.');
        }

        $token = Cache::get('amadeus.access_token');
        if (! is_string($token)) {
            try {
                $tokenResponse = Http::asForm()
                    ->acceptJson()
                    ->timeout(15)
                    ->post(rtrim($baseUrl, '/').'/v1/security/oauth2/token', [
                        'grant_type' => 'client_credentials',
                        'client_id' => $config['api_key'],
                        'client_secret' => $config['api_secret'],
                    ]);
            } catch (ConnectionException $exception) {
                report($exception);
                throw new RuntimeException('Flight supplier authentication is temporarily unavailable.');
            }
            if (! $tokenResponse->successful() || ! is_string($tokenResponse->json('access_token'))) {
                logger()->warning('Amadeus authentication failed.', ['http_status' => $tokenResponse->status()]);
                throw new RuntimeException('Flight supplier authentication failed.');
            }
            $token = $tokenResponse->json('access_token');
            Cache::put('amadeus.access_token', $token, max(1, (int) $tokenResponse->json('expires_in', 1800) - 60));
        }

        try {
            $request = Http::withToken($token)->acceptJson()->timeout(20);
            $response = match ($method) {
                'GET' => $request->get(rtrim($baseUrl, '/').$path, $payload),
                'DELETE' => $request->delete(rtrim($baseUrl, '/').$path),
                default => $request->asJson()->post(rtrim($baseUrl, '/').$path, $payload),
            };
        } catch (ConnectionException $exception) {
            report($exception);
            throw new RuntimeException('Flight supplier is temporarily unavailable.');
        }

        if (! $response->successful()) {
            logger()->warning('Amadeus API request failed.', ['http_status' => $response->status(), 'path' => $path]);
            throw new RuntimeException('Flight supplier request failed. Please retry later.');
        }

        if ($response->status() === 204) {
            return ['status' => 'CANCELLED'];
        }
        if (! is_array($response->json())) {
            throw new RuntimeException('Flight supplier returned an invalid response.');
        }

        return $response->json();
    }
}
