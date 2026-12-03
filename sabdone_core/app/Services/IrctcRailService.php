<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use JsonException;
use RuntimeException;

class IrctcRailService
{
    public function search(array $criteria): array
    {
        validator($criteria, [
            'source' => ['required', 'string', 'max:20'],
            'destination' => ['required', 'string', 'max:20', 'different:source'],
            'journeyDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'quota' => ['required', 'string', 'max:20'],
        ])->validate();

        return $this->request('POST', '/v1/trains/search', $criteria);
    }

    public function availability(array $criteria): array
    {
        validator($criteria, [
            'trainNumber' => ['required', 'string', 'max:20'],
            'journeyDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'source' => ['required', 'string', 'max:20'],
            'destination' => ['required', 'string', 'max:20', 'different:source'],
            'quota' => ['required', 'string', 'max:20'],
            'classCode' => ['required', 'string', 'max:20'],
        ])->validate();

        return $this->request('POST', '/v1/trains/availability', $criteria);
    }

    public function createBooking(array $booking): array
    {
        validator($booking, [
            'fareLockToken' => ['required', 'string', 'max:120'],
            'clientRefId' => ['required', 'string', 'max:80'],
            'boardingStation' => ['required', 'string', 'max:20'],
            'mobile' => ['required', 'string', 'max:24'],
            'email' => ['required', 'email', 'max:255'],
            'passengers' => ['required', 'array', 'min:1', 'max:6'],
            'passengers.*' => ['required', 'array'],
            'passengers.*.name' => ['required', 'string', 'max:120'],
            'passengers.*.age' => ['required', 'integer', 'min:1', 'max:120'],
            'passengers.*.gender' => ['required', 'in:M,F,O,male,female,other'],
        ])->validate();

        return $this->request('POST', '/v1/bookings/create', $booking);
    }

    public function booking(string $pnr): array
    {
        validator(['pnr' => $pnr], ['pnr' => ['required', 'alpha_num', 'min:6', 'max:20']])->validate();

        return $this->request('GET', '/v1/bookings/pnr/'.rawurlencode($pnr));
    }

    public function cancelBooking(string $pnr, ?string $ticketNumber = null): array
    {
        validator([
            'pnr' => $pnr,
            'ticketNumber' => $ticketNumber,
        ], [
            'pnr' => ['required', 'alpha_num', 'min:6', 'max:20'],
            'ticketNumber' => ['nullable', 'alpha_num', 'max:30'],
        ])->validate();

        return $this->request('POST', '/v1/bookings/cancel', [
            'pnr' => $pnr,
            'ticketNumber' => $ticketNumber,
            'cancelAll' => true,
        ]);
    }

    /**
     * Verify the provider's raw-body HMAC before using a rail webhook payload.
     *
     * @throws JsonException
     */
    public function verifyWebhook(string $rawBody, string $signature): array
    {
        $secret = config('services.travel.rail.webhook_secret');
        if (! is_string($secret) || $secret === '') {
            throw new RuntimeException('Rail webhook verification is not configured.');
        }

        if (! hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature)) {
            throw new RuntimeException('Rail webhook signature verification failed.');
        }

        $payload = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($payload)) {
            throw new RuntimeException('Rail webhook payload must be a JSON object.');
        }

        return $payload;
    }

    private function request(string $method, string $path, array $body = []): array
    {
        $config = config('services.travel.rail');
        foreach (['base_url', 'client_id', 'client_secret', 'agent_id'] as $required) {
            if (! is_string($config[$required] ?? null) || trim($config[$required]) === '') {
                throw new RuntimeException('Rail supplier URL and credentials are required.');
            }
        }
        if (! filter_var($config['base_url'], FILTER_VALIDATE_URL) || ! str_starts_with($config['base_url'], 'https://')) {
            throw new RuntimeException('Rail supplier base URL must be a valid HTTPS URL.');
        }

        $token = $this->accessToken($config);
        try {
            $request = Http::acceptJson()
                ->withToken($token)
                ->withHeader('X-Agent-ID', $config['agent_id'])
                ->timeout(20);
            $response = $method === 'GET'
                ? $request->get(rtrim($config['base_url'], '/').$path)
                : $request->asJson()->post(rtrim($config['base_url'], '/').$path, $body);
        } catch (ConnectionException $exception) {
            report($exception);
            throw new RuntimeException('Rail supplier is temporarily unavailable.');
        }

        if (! $response->successful() || ! is_array($response->json())) {
            logger()->warning('Rail supplier request failed.', ['http_status' => $response->status(), 'path' => $path]);
            throw new RuntimeException('Rail supplier request failed. Please retry later.');
        }

        return $response->json();
    }

    private function accessToken(array $config): string
    {
        $cacheKey = 'rail.access_token.'.hash('sha256', $config['base_url'].'|'.$config['client_id']);
        $token = Cache::get($cacheKey);
        if (is_string($token)) {
            return $token;
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(15)
                ->post(rtrim($config['base_url'], '/').'/oauth/token', [
                    'grant_type' => 'client_credentials',
                    'client_id' => $config['client_id'],
                    'client_secret' => $config['client_secret'],
                ]);
        } catch (ConnectionException $exception) {
            report($exception);
            throw new RuntimeException('Rail supplier authentication is temporarily unavailable.');
        }

        $accessToken = $response->json('access_token');
        if (! $response->successful() || ! is_string($accessToken) || $accessToken === '') {
            logger()->warning('Rail supplier authentication failed.', ['http_status' => $response->status()]);
            throw new RuntimeException('Rail supplier authentication failed.');
        }

        Cache::put($cacheKey, $accessToken, max(1, (int) $response->json('expires_in', 1800) - 60));

        return $accessToken;
    }
}
