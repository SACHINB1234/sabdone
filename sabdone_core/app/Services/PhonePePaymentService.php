<?php

namespace App\Services;

use App\Exceptions\InvalidPaymentWebhookException;
use App\Jobs\FulfillTravelBookingJob;
use App\Models\Booking;
use App\Models\PaymentTransaction;
use App\Models\PaymentWebhookEvent;
use App\Models\TempleSlot;
use App\Models\Wallet;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class PhonePePaymentService
{
    public function __construct(
        private readonly QrTokenService $qrTokens,
        private readonly HotelReservationService $hotelReservations,
        private readonly BookingInventoryService $inventory,
        private readonly RefundReconciliationService $refundLedger,
    ) {}

    public function createOrder(Booking $booking): PaymentTransaction
    {
        $config = $this->credentials();
        $transaction = DB::transaction(function () use ($booking): PaymentTransaction {
            $lockedBooking = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            if ($lockedBooking->status !== 'pending' || $lockedBooking->currency !== 'INR') {
                throw new RuntimeException('Only pending INR bookings can be paid online.');
            }

            $amountMinor = $this->toMinorUnits((string) $lockedBooking->total_amount);
            if ($amountMinor < 100) {
                throw new RuntimeException('PhonePe orders must be at least ₹1.00.');
            }

            $transaction = $lockedBooking->paymentTransactions()->first();
            if ($transaction && in_array($transaction->status, ['captured', 'refund_required', 'refund_requested', 'refund_pending', 'refunded', 'partially_refunded'], true)) {
                throw new RuntimeException('This booking already has a completed payment.');
            }
            if ($transaction && $transaction->status === 'creating') {
                throw new RuntimeException('A payment order is already being created for this booking.');
            }
            if ($transaction && $transaction->provider !== 'phonepe' && $transaction->status !== 'failed') {
                throw new RuntimeException('Another payment provider already has an active order for this booking.');
            }
            if ($transaction && $transaction->provider === 'phonepe' && $transaction->status === 'created' && $transaction->provider_order_id) {
                return $transaction;
            }

            $attributes = [
                'user_id' => $lockedBooking->user_id,
                'provider' => 'phonepe',
                'merchant_reference' => 'SD'.Str::upper(Str::random(24)),
                'provider_order_id' => null,
                'provider_payment_id' => null,
                'provider_refund_id' => null,
                'amount_minor' => $amountMinor,
                'refunded_amount_minor' => 0,
                'currency' => $lockedBooking->currency,
                'status' => 'creating',
                'metadata' => [],
                'failure_reason' => null,
            ];

            if ($transaction) {
                $transaction->update($attributes);

                return $transaction->fresh();
            }

            return $lockedBooking->paymentTransactions()->create($attributes);
        });

        if ($transaction->provider_order_id) {
            return $transaction;
        }

        try {
            $response = $this->apiRequest('POST', '/checkout/v2/pay', [
                'merchantOrderId' => $transaction->merchant_reference,
                'amount' => $transaction->amount_minor,
                'expireAfter' => 1200,
                'metaInfo' => ['udf1' => $transaction->booking->reference],
                'paymentFlow' => [
                    'type' => 'PG_CHECKOUT',
                    'message' => $transaction->booking->title,
                    'merchantUrls' => ['redirectUrl' => route('account')],
                ],
            ], $config);
        } catch (RuntimeException $exception) {
            $transaction->update(['status' => 'failed', 'failure_reason' => 'PhonePe order creation failed.']);
            throw $exception;
        }

        $orderId = $response['orderId'] ?? null;
        $redirectUrl = $response['redirectUrl'] ?? null;
        if (
            ! is_string($orderId) || $orderId === ''
            || (isset($response['merchantOrderId']) && $response['merchantOrderId'] !== $transaction->merchant_reference)
            || ! is_string($redirectUrl) || ! str_starts_with($redirectUrl, 'https://')
        ) {
            $transaction->update(['status' => 'failed', 'failure_reason' => 'PhonePe did not return a valid checkout order.']);
            logger()->warning('PhonePe order creation response was incomplete.', ['http_status' => 200]);
            throw new RuntimeException('PhonePe could not create a checkout order.');
        }

        $transaction->update([
            'provider_order_id' => $orderId,
            'status' => 'created',
            'metadata' => ['checkout_url' => $redirectUrl],
        ]);

        return $transaction->fresh();
    }

    public function verify(PaymentTransaction $transaction): string
    {
        if ($transaction->provider !== 'phonepe' || $transaction->status === 'failed') {
            throw new RuntimeException('This is not a payable PhonePe transaction.');
        }

        $response = $this->apiRequest(
            'GET',
            '/checkout/v2/order/'.rawurlencode($transaction->merchant_reference).'/status',
            [],
            $this->credentials(),
            ['details' => 'true'],
        );

        if (
            ($response['merchantOrderId'] ?? null) !== $transaction->merchant_reference
            || ($response['orderId'] ?? null) !== $transaction->provider_order_id
            || (int) ($response['amount'] ?? 0) !== $transaction->amount_minor
        ) {
            throw new RuntimeException('PhonePe order status does not match the stored payment.');
        }

        if (($response['state'] ?? null) === 'PENDING') {
            return 'pending';
        }
        if (($response['state'] ?? null) !== 'COMPLETED') {
            $transaction->update([
                'status' => 'failed',
                'failure_reason' => 'PhonePe did not report a completed payment.',
            ]);

            return 'failed';
        }

        $paymentDetails = $response['paymentDetails'][0] ?? [];
        if (! is_array($paymentDetails)) {
            throw new RuntimeException('PhonePe completed order did not include valid payment details.');
        }
        $payment = [
            'id' => $paymentDetails['transactionId'] ?? $transaction->provider_order_id,
            'method' => $paymentDetails['paymentMode'] ?? null,
        ];
        if (! is_string($payment['id']) || $payment['id'] === '') {
            throw new RuntimeException('PhonePe completed order did not include a payment reference.');
        }

        return $this->markCaptured($transaction, $payment);
    }

    public function processWebhook(string $rawBody, string $signature): bool
    {
        $username = config('services.payments.phonepe.webhook_username');
        $password = config('services.payments.phonepe.webhook_password');
        if (! is_string($username) || $username === '' || ! is_string($password) || $password === '') {
            throw new RuntimeException('PhonePe webhook verification is not configured.');
        }
        $expected = hash('sha256', $username.':'.$password);
        $provided = preg_replace('/^SHA256\s+/i', '', trim($signature));
        if (! is_string($provided) || ! hash_equals($expected, strtolower($provided))) {
            throw new InvalidPaymentWebhookException('PhonePe webhook signature verification failed.');
        }

        $payload = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        $merchantReference = $payload['merchantOrderId'] ?? $payload['payload']['merchantOrderId'] ?? null;
        $merchantRefundId = $payload['merchantRefundId'] ?? $payload['payload']['merchantRefundId'] ?? null;
        if (is_string($merchantRefundId)) {
            $this->processRefundWebhook($merchantRefundId, $payload);
        } elseif (is_string($merchantReference)) {
            $transaction = PaymentTransaction::query()
                ->where('provider', 'phonepe')
                ->where('merchant_reference', $merchantReference)
                ->firstOrFail();
            $this->verify($transaction);
        } else {
            throw new InvalidPaymentWebhookException('PhonePe webhook does not include a payment or refund reference.');
        }

        $eventId = is_string($payload['eventId'] ?? null)
            ? $payload['eventId']
            : hash('sha256', $rawBody);

        return (bool) PaymentWebhookEvent::query()->insertOrIgnore([
            'provider' => 'phonepe',
            'event_id' => $eventId,
            'event_type' => is_string($payload['event'] ?? null) ? $payload['event'] : 'payment.status',
            'payload_hash' => hash('sha256', $rawBody),
            'processed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function processRefundWebhook(string $merchantRefundId, array $payload): void
    {
        $originalReference = $payload['originalMerchantOrderId'] ?? $payload['payload']['originalMerchantOrderId'] ?? null;
        if (! is_string($originalReference)) {
            throw new InvalidPaymentWebhookException('PhonePe refund webhook does not include the original merchant order.');
        }

        $transaction = PaymentTransaction::query()
            ->where('provider', 'phonepe')
            ->where('merchant_reference', $originalReference)
            ->firstOrFail();
        $response = $this->apiRequest(
            'GET',
            '/payments/v2/refund/'.rawurlencode($merchantRefundId).'/status',
            [],
            $this->credentials(),
        );
        $refundId = $response['refundId'] ?? null;
        $amount = $response['amount'] ?? null;
        $state = $response['state'] ?? null;
        if (
            ($response['originalMerchantOrderId'] ?? null) !== $transaction->merchant_reference
            || ($response['merchantRefundId'] ?? null) !== $merchantRefundId
            || ! is_string($refundId) || $refundId === ''
            || ! is_numeric($amount) || (int) $amount < 1 || (int) $amount > $transaction->amount_minor
            || ! in_array($state, ['COMPLETED', 'PENDING', 'INITIATED', 'FAILED'], true)
        ) {
            throw new RuntimeException('PhonePe refund status does not match the stored payment.');
        }

        DB::transaction(function () use ($transaction, $merchantRefundId, $refundId, $amount, $state): void {
            $locked = PaymentTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            $metadata = $locked->metadata ?? [];
            $refunds = $metadata['provider_refunds'] ?? [];
            $priorRefund = $refunds[$merchantRefundId] ?? null;
            if (is_array($priorRefund) && (int) ($priorRefund['amount_minor'] ?? 0) !== (int) $amount) {
                throw new RuntimeException('PhonePe refund amount changed for an existing refund reference.');
            }
            $alreadyApplied = is_array($priorRefund) && ($priorRefund['status'] ?? null) === 'COMPLETED';
            $isCompleted = $state === 'COMPLETED';
            $totalRefunded = min(
                $locked->amount_minor,
                $locked->refunded_amount_minor + ($isCompleted && ! $alreadyApplied ? (int) $amount : 0),
            );
            $status = match ($state) {
                'COMPLETED' => $totalRefunded >= $locked->amount_minor ? 'refunded' : 'partially_refunded',
                'PENDING', 'INITIATED' => 'refund_pending',
                'FAILED' => $locked->failure_reason ? 'refund_required' : 'captured',
            };
            $refunds[$merchantRefundId] = ['amount_minor' => (int) $amount, 'status' => $state];
            $metadata['provider_refunds'] = $refunds;
            $locked->update([
                'provider_refund_id' => $refundId,
                'refunded_amount_minor' => $totalRefunded,
                'status' => $status,
                'metadata' => $metadata,
            ]);
            if (in_array($status, ['refunded', 'partially_refunded'], true)) {
                $booking = $locked->booking;
                $wasConfirmed = $booking->status === 'confirmed';
                $booking->update(['status' => $status === 'refunded' ? 'refunded' : 'cancelled']);
                $this->inventory->releaseAfterRefund($booking, $wasConfirmed);
                $this->refundLedger->recordProviderRefund($locked->fresh(), (int) $amount);
            }
        });

    }

    public function refund(PaymentTransaction $transaction, ?int $amountMinor = null): array
    {
        $locked = DB::transaction(function () use ($transaction, $amountMinor): PaymentTransaction {
            $current = PaymentTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            if (
                $current->provider !== 'phonepe'
                || ! in_array($current->status, ['captured', 'refund_required'], true)
            ) {
                throw new RuntimeException('Only captured PhonePe payments can be refunded.');
            }
            $amountMinor = $amountMinor ?? ($current->amount_minor - $current->refunded_amount_minor);
            if ($amountMinor < 1 || $amountMinor > $current->amount_minor - $current->refunded_amount_minor) {
                throw new RuntimeException('The requested PhonePe refund amount is invalid.');
            }
            $merchantRefundId = $current->merchant_reference.'R';
            $current->update([
                'status' => 'refund_requested',
                'metadata' => array_merge($current->metadata ?? [], [
                    'requested_refund_amount_minor' => $amountMinor,
                    'requested_merchant_refund_id' => $merchantRefundId,
                ]),
            ]);

            return $current->fresh();
        });
        $requestedAmount = (int) ($locked->metadata['requested_refund_amount_minor'] ?? 0);
        $merchantRefundId = (string) ($locked->metadata['requested_merchant_refund_id'] ?? '');

        try {
            $response = $this->apiRequest('POST', '/payments/v2/refund', [
                'merchantRefundId' => $merchantRefundId,
                'originalMerchantOrderId' => $locked->merchant_reference,
                'amount' => $requestedAmount,
            ], $this->credentials());
        } catch (RuntimeException $exception) {
            $locked->update(['status' => $locked->failure_reason ? 'refund_required' : 'captured']);
            throw $exception;
        }

        $refundId = $response['refundId'] ?? null;
        $refundAmount = $response['amount'] ?? null;
        if (
            ! is_string($refundId) || $refundId === ''
            || ! is_numeric($refundAmount) || (int) $refundAmount !== $requestedAmount
            || (isset($response['originalMerchantOrderId']) && $response['originalMerchantOrderId'] !== $locked->merchant_reference)
        ) {
            $locked->update(['status' => $locked->failure_reason ? 'refund_required' : 'captured']);
            throw new RuntimeException('PhonePe refund details do not match the stored payment.');
        }
        if (($response['state'] ?? null) === 'FAILED') {
            $locked->update(['status' => $locked->failure_reason ? 'refund_required' : 'captured']);
            throw new RuntimeException('PhonePe reported that the refund failed.');
        }
        if (! in_array($response['state'] ?? null, ['COMPLETED', 'PENDING', 'INITIATED'], true)) {
            $locked->update(['status' => $locked->failure_reason ? 'refund_required' : 'captured']);
            throw new RuntimeException('PhonePe returned an unsupported refund state.');
        }

        $isCompleted = ($response['state'] ?? null) === 'COMPLETED';
        $totalRefunded = $locked->refunded_amount_minor + ($isCompleted ? $requestedAmount : 0);
        $metadata = $locked->metadata ?? [];
        $refunds = $metadata['provider_refunds'] ?? [];
        $refunds[$merchantRefundId] = [
            'amount_minor' => $requestedAmount,
            'status' => (string) ($response['state'] ?? ''),
        ];
        $metadata['provider_refunds'] = $refunds;
        $locked->update([
            'provider_refund_id' => $refundId,
            'refunded_amount_minor' => $totalRefunded,
            'metadata' => $metadata,
            'status' => $isCompleted
                ? ($totalRefunded >= $locked->amount_minor ? 'refunded' : 'partially_refunded')
                : 'refund_pending',
        ]);
        if ($isCompleted) {
            $booking = $locked->booking;
            $wasConfirmed = $booking->status === 'confirmed';
            $booking->update(['status' => $totalRefunded >= $locked->amount_minor ? 'refunded' : 'cancelled']);
            $this->inventory->releaseAfterRefund($booking, $wasConfirmed);
        }
        $this->refundLedger->recordProviderRefund(
            $locked->fresh(),
            $requestedAmount,
            $isCompleted ? 'completed' : 'pending',
        );

        return $response;
    }

    private function markCaptured(PaymentTransaction $transaction, array $payment): string
    {
        return DB::transaction(function () use ($transaction, $payment): string {
            $locked = PaymentTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            if (in_array($locked->status, ['captured', 'refund_required', 'refund_pending', 'refunded'], true)) {
                return $locked->status === 'refund_required' ? 'refund_required' : 'captured';
            }

            $booking = Booking::query()->lockForUpdate()->findOrFail($locked->booking_id);
            $refundReason = null;
            if ($booking->status !== 'pending') {
                $refundReason = 'PhonePe payment captured after the booking was no longer payable; refund review required.';
            } elseif ($booking->type === 'hotel' && ! $this->hotelReservations->confirmForBooking($booking)) {
                $refundReason = 'Hotel room capacity changed before payment confirmation; refund review required.';
            } elseif (in_array($booking->type, ['vip_darshan', 'vvip_darshan', 'online_darshan'], true)) {
                $slot = TempleSlot::query()->lockForUpdate()->find((int) ($booking->details['slot_id'] ?? 0));
                if (
                    ! $slot
                    || ! $slot->is_active
                    || $slot->slot_date->toDateString() < today()->toDateString()
                    || $slot->booked_count >= $slot->quota
                ) {
                    $refundReason = 'PhonePe payment captured after Darshan capacity was exhausted; refund review required.';
                } else {
                    $slot->increment('booked_count');
                }
            }

            $locked->update([
                'provider_payment_id' => $payment['id'],
                'payment_method' => $payment['method'],
                'status' => $refundReason ? 'refund_required' : 'captured',
                'captured_at' => now(),
                'failure_reason' => $refundReason,
            ]);

            if ($refundReason) {
                return 'refund_required';
            }

            $isTravelBooking = in_array($booking->type, ['flight', 'rail', 'bus'], true);
            $booking->update(['status' => $isTravelBooking ? 'pnr_pending' : 'confirmed']);
            if (! $isTravelBooking) {
                $this->qrTokens->issue($booking);
            } else {
                DB::afterCommit(fn () => FulfillTravelBookingJob::dispatch($booking->id));
            }
            $cashbackPercent = (float) config('services.payments.cashback_percent', 0);
            if ($cashbackPercent > 0 && $cashbackPercent <= 100) {
                $cashbackMinor = (int) round($locked->amount_minor * $cashbackPercent / 100);
                if ($cashbackMinor > 0) {
                    $wallet = Wallet::query()->firstOrCreate(['user_id' => $booking->user_id]);
                    $wallet = Wallet::query()->lockForUpdate()->findOrFail($wallet->id);
                    $cashbackAmount = number_format($cashbackMinor / 100, 2, '.', '');
                    $wallet->increment('cashback_balance', $cashbackAmount);
                    $wallet->transactions()->create([
                        'type' => 'cashback',
                        'amount' => $cashbackAmount,
                        'reference' => 'cashback:'.$locked->merchant_reference,
                        'description' => 'SabDone booking cashback',
                        'status' => 'completed',
                    ]);
                }
            }

            return 'captured';
        });
    }

    private function apiRequest(
        string $method,
        string $path,
        array $body,
        array $config,
        array $query = [],
    ): array {
        $token = $this->accessToken($config);
        [, $baseUrl] = $this->urls($config['environment']);
        try {
            $request = Http::acceptJson()
                ->withHeader('Authorization', 'O-Bearer '.$token)
                ->timeout(20);
            $response = $method === 'GET'
                ? $request->get($baseUrl.$path, $query)
                : $request->asJson()->post($baseUrl.$path, $body);
        } catch (ConnectionException $exception) {
            report($exception);
            throw new RuntimeException('PhonePe is temporarily unavailable.');
        }

        if (! $response->successful() || ! is_array($response->json())) {
            logger()->warning('PhonePe API request failed.', ['http_status' => $response->status(), 'path' => $path]);
            throw new RuntimeException('PhonePe request failed. Please retry later.');
        }

        return $response->json();
    }

    private function accessToken(array $config): string
    {
        foreach (['client_id', 'client_secret', 'client_version'] as $required) {
            if (! is_string($config[$required] ?? null) || trim($config[$required]) === '') {
                throw new RuntimeException('PhonePe client credentials are not configured.');
            }
        }
        [$tokenUrl] = $this->urls($config['environment']);
        $cacheKey = 'phonepe.access_token.'.hash('sha256', $config['client_id'].'|'.$config['environment']);
        $token = Cache::get($cacheKey);
        if (is_string($token)) {
            return $token;
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(15)
                ->post($tokenUrl, [
                    'client_id' => $config['client_id'],
                    'client_secret' => $config['client_secret'],
                    'client_version' => $config['client_version'],
                    'grant_type' => 'client_credentials',
                ]);
        } catch (ConnectionException $exception) {
            report($exception);
            throw new RuntimeException('PhonePe authentication is temporarily unavailable.');
        }

        $accessToken = $response->json('access_token');
        if (! $response->successful() || ! is_string($accessToken) || $accessToken === '') {
            logger()->warning('PhonePe authentication failed.', ['http_status' => $response->status()]);
            throw new RuntimeException('PhonePe authentication failed.');
        }

        Cache::put($cacheKey, $accessToken, max(1, (int) $response->json('expires_in', 1800) - 60));

        return $accessToken;
    }

    private function credentials(): array
    {
        $config = config('services.payments.phonepe');
        $this->urls($config['environment'] ?? null);

        return $config;
    }

    private function urls(mixed $environment): array
    {
        if ($environment === 'sandbox') {
            return [
                'https://api-preprod.phonepe.com/apis/pg-sandbox/v1/oauth/token',
                'https://api-preprod.phonepe.com/apis/pg-sandbox',
            ];
        }
        if ($environment === 'production') {
            return [
                'https://api.phonepe.com/apis/identity-manager/v1/oauth/token',
                'https://api.phonepe.com/apis/pg',
            ];
        }

        throw new RuntimeException('PhonePe environment must be sandbox or production.');
    }

    private function toMinorUnits(string $amount): int
    {
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $amount)) {
            throw new RuntimeException('Booking amount is invalid.');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '0');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }
}
