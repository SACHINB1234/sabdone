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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class CashfreePaymentService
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
                throw new RuntimeException('Cashfree orders must be at least ₹1.00.');
            }

            $transaction = $lockedBooking->paymentTransactions()->first();
            if ($transaction && in_array($transaction->status, ['captured', 'refund_required', 'refund_requested', 'refund_pending', 'refunded', 'partially_refunded'], true)) {
                throw new RuntimeException('This booking already has a completed payment.');
            }
            if ($transaction && $transaction->status === 'creating') {
                throw new RuntimeException('A payment order is already being created for this booking.');
            }
            if ($transaction && $transaction->provider !== 'cashfree' && $transaction->status !== 'failed') {
                throw new RuntimeException('Another payment provider already has an active order for this booking.');
            }
            if ($transaction && $transaction->provider === 'cashfree' && $transaction->status === 'created' && $transaction->provider_order_id) {
                return $transaction;
            }

            $attributes = [
                'user_id' => $lockedBooking->user_id,
                'provider' => 'cashfree',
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

        $user = $transaction->user;
        $phone = preg_replace('/\D+/', '', (string) $user->phone);
        $countryCode = preg_replace('/\D+/', '', (string) $config['customer_phone_country_code']);
        if (! is_string($phone) || strlen($phone) < 10 || ! is_string($countryCode) || $countryCode === '') {
            $transaction->update(['status' => 'failed', 'failure_reason' => 'A verified customer phone number is required by Cashfree.']);
            throw new RuntimeException('Add a valid verified phone number to your account before using Cashfree.');
        }
        $phone = substr($phone, -10);
        if (! is_string($user->email) || trim($user->email) === '') {
            $transaction->update(['status' => 'failed', 'failure_reason' => 'A customer email address is required by Cashfree.']);
            throw new RuntimeException('Add an email address to your account before using Cashfree.');
        }

        try {
            $response = $this->request(
                'POST',
                '/orders',
                [
                    'order_id' => $transaction->merchant_reference,
                    'order_amount' => number_format($transaction->amount_minor / 100, 2, '.', ''),
                    'order_currency' => 'INR',
                    'customer_details' => [
                        'customer_id' => 'user_'.$user->id,
                        'customer_name' => $user->name,
                        'customer_email' => $user->email,
                        'customer_phone' => $countryCode.$phone,
                    ],
                    'order_meta' => [
                        'return_url' => route('account').'?cashfree_order_id={order_id}',
                    ],
                    'order_note' => $transaction->booking->title,
                ],
                $config,
                $transaction->merchant_reference,
            );
        } catch (RuntimeException $exception) {
            $transaction->update(['status' => 'failed', 'failure_reason' => 'Cashfree order creation failed.']);
            throw $exception;
        }

        $providerOrderId = $response['order_id'] ?? null;
        $paymentSessionId = $response['payment_session_id'] ?? null;
        if (
            $providerOrderId !== $transaction->merchant_reference
            || ! is_string($paymentSessionId)
            || $paymentSessionId === ''
        ) {
            $transaction->update(['status' => 'failed', 'failure_reason' => 'Cashfree returned an invalid order response.']);
            throw new RuntimeException('Cashfree could not create a checkout session.');
        }

        $transaction->update([
            'provider_order_id' => $providerOrderId,
            'status' => 'created',
            'metadata' => ['payment_session_id' => $paymentSessionId],
        ]);

        return $transaction->fresh();
    }

    public function verify(PaymentTransaction $transaction, ?string $webhookPaymentId = null, ?string $method = null): string
    {
        if ($transaction->provider !== 'cashfree' || ! $transaction->provider_order_id) {
            throw new RuntimeException('This is not a valid Cashfree payment transaction.');
        }

        $config = $this->credentials();
        $order = $this->request('GET', '/orders/'.rawurlencode($transaction->provider_order_id), [], $config);
        $orderAmount = $this->toMinorUnits((string) ($order['order_amount'] ?? '0'));
        if (
            ($order['order_id'] ?? null) !== $transaction->provider_order_id
            || $orderAmount !== $transaction->amount_minor
            || ($order['order_currency'] ?? null) !== $transaction->currency
        ) {
            throw new RuntimeException('Cashfree order details do not match the stored payment.');
        }

        if (($order['order_status'] ?? null) !== 'PAID') {
            if (in_array($order['order_status'] ?? null, ['EXPIRED', 'TERMINATED', 'CANCELLED'], true)) {
                $transaction->update([
                    'status' => 'failed',
                    'failure_reason' => 'Cashfree order expired or was cancelled.',
                ]);

                return 'failed';
            }

            return 'pending';
        }

        $paymentId = $webhookPaymentId;
        if ($paymentId === null) {
            $payments = $this->request('GET', '/orders/'.rawurlencode($transaction->provider_order_id).'/payments', [], $config);
            $successfulPayment = collect($payments)->first(fn ($payment) => is_array($payment) && ($payment['payment_status'] ?? null) === 'SUCCESS');
            $paymentId = is_array($successfulPayment) ? ($successfulPayment['cf_payment_id'] ?? null) : null;
            $method = is_array($successfulPayment) ? ($successfulPayment['payment_group'] ?? null) : $method;
        }
        if (! is_string($paymentId) || $paymentId === '') {
            throw new RuntimeException('Cashfree order is paid but no successful payment reference was returned.');
        }

        return $this->markCaptured($transaction, $paymentId, $method);
    }

    public function processWebhook(string $rawBody, string $timestamp, string $signature): bool
    {
        $secret = $this->credentials()['webhook_secret'];
        $expected = base64_encode(hash_hmac('sha256', $timestamp.$rawBody, $secret, true));
        if (! hash_equals($expected, $signature)) {
            throw new InvalidPaymentWebhookException('Cashfree webhook signature verification failed.');
        }

        $payload = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($payload)) {
            throw new InvalidPaymentWebhookException('Cashfree webhook payload must be a JSON object.');
        }

        $eventType = $payload['type'] ?? $payload['event'] ?? null;
        $data = $payload['data'] ?? [];
        $orderId = $data['order']['order_id'] ?? null;
        if (! is_string($eventType) || ! is_string($orderId)) {
            throw new InvalidPaymentWebhookException('Cashfree webhook is missing event or order identity.');
        }
        $transaction = PaymentTransaction::query()
            ->where('provider', 'cashfree')
            ->where('provider_order_id', $orderId)
            ->firstOrFail();

        if (str_contains(strtoupper($eventType), 'REFUND')) {
            $this->reconcileRefund($transaction, $data['refund'] ?? []);
        } elseif (
            str_contains(strtoupper($eventType), 'SUCCESS')
            || ($data['payment']['payment_status'] ?? null) === 'SUCCESS'
        ) {
            $payment = $data['payment'] ?? [];
            $paymentId = $payment['cf_payment_id'] ?? null;
            $method = $payment['payment_group'] ?? null;
            $this->verify($transaction, is_string($paymentId) ? $paymentId : null, is_string($method) ? $method : null);
        } elseif (
            str_contains(strtoupper($eventType), 'FAILED')
            || ($data['payment']['payment_status'] ?? null) === 'FAILED'
        ) {
            PaymentTransaction::query()
                ->whereKey($transaction->id)
                ->where('status', 'created')
                ->update([
                    'status' => 'failed',
                    'failure_reason' => 'Cashfree reported a failed payment.',
                    'updated_at' => now(),
                ]);
        }

        $eventId = (string) ($data['payment']['cf_payment_id'] ?? $data['refund']['cf_refund_id'] ?? hash('sha256', $rawBody));

        return (bool) PaymentWebhookEvent::query()->insertOrIgnore([
            'provider' => 'cashfree',
            'event_id' => $eventType.':'.$eventId,
            'event_type' => $eventType,
            'payload_hash' => hash('sha256', $rawBody),
            'processed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function refund(PaymentTransaction $transaction, ?int $amountMinor = null): array
    {
        $locked = DB::transaction(function () use ($transaction, $amountMinor): PaymentTransaction {
            $current = PaymentTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            if (
                $current->provider !== 'cashfree'
                || ! in_array($current->status, ['captured', 'refund_required'], true)
                || ! $current->provider_order_id
            ) {
                throw new RuntimeException('Only captured Cashfree payments can be refunded.');
            }
            $amountMinor = $amountMinor ?? ($current->amount_minor - $current->refunded_amount_minor);
            if ($amountMinor < 1 || $amountMinor > $current->amount_minor - $current->refunded_amount_minor) {
                throw new RuntimeException('The requested Cashfree refund amount is invalid.');
            }
            $current->update([
                'status' => 'refund_requested',
                'metadata' => array_merge($current->metadata ?? [], ['requested_refund_amount_minor' => $amountMinor]),
            ]);

            return $current->fresh();
        });

        $requestedAmount = (int) ($locked->metadata['requested_refund_amount_minor'] ?? 0);
        try {
            $refund = $this->request(
                'POST',
                '/orders/'.rawurlencode($locked->provider_order_id).'/refunds',
                [
                    'refund_amount' => number_format($requestedAmount / 100, 2, '.', ''),
                    'refund_id' => 'RF'.Str::upper(Str::random(26)),
                    'refund_note' => 'SabDone booking refund '.$locked->booking->reference,
                    'refund_speed' => 'STANDARD',
                ],
                $this->credentials(),
            );
        } catch (RuntimeException $exception) {
            $locked->update(['status' => $locked->failure_reason ? 'refund_required' : 'captured']);
            throw $exception;
        }

        if (! is_string($refund['cf_refund_id'] ?? null) || (int) round(((float) ($refund['refund_amount'] ?? 0)) * 100) !== $requestedAmount) {
            $locked->update(['status' => $locked->failure_reason ? 'refund_required' : 'captured']);
            throw new RuntimeException('Cashfree refund details do not match the stored payment.');
        }
        $this->applyRefundStatus($locked, $refund);

        return $refund;
    }

    private function reconcileRefund(PaymentTransaction $transaction, array $webhookRefund): void
    {
        $refundId = $webhookRefund['cf_refund_id'] ?? null;
        if (! is_string($refundId) || $refundId === '') {
            throw new InvalidPaymentWebhookException('Cashfree refund event has no refund reference.');
        }

        $refund = $this->request(
            'GET',
            '/orders/'.rawurlencode($transaction->provider_order_id).'/refunds/'.rawurlencode($refundId),
            [],
            $this->credentials(),
        );
        if (($refund['cf_refund_id'] ?? null) !== $refundId) {
            throw new RuntimeException('Cashfree refund status does not match the webhook.');
        }

        $this->applyRefundStatus($transaction, $refund);
    }

    private function applyRefundStatus(PaymentTransaction $transaction, array $refund): void
    {
        $status = strtoupper((string) ($refund['refund_status'] ?? ''));
        $amountMinor = (int) round(((float) ($refund['refund_amount'] ?? 0)) * 100);
        if ($amountMinor < 1 || $amountMinor > $transaction->amount_minor) {
            throw new RuntimeException('Cashfree returned an invalid refund amount.');
        }

        DB::transaction(function () use ($transaction, $refund, $status, $amountMinor): void {
            $locked = PaymentTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            $refundId = $refund['cf_refund_id'];
            $metadata = $locked->metadata ?? [];
            $refunds = $metadata['provider_refunds'] ?? [];
            $priorRefund = $refunds[$refundId] ?? null;
            if (is_array($priorRefund) && (int) ($priorRefund['amount_minor'] ?? 0) !== $amountMinor) {
                throw new RuntimeException('Cashfree refund amount changed for an existing refund reference.');
            }
            $alreadyApplied = is_array($priorRefund) && ($priorRefund['status'] ?? null) === 'SUCCESS';
            $isSuccess = $status === 'SUCCESS';
            $totalRefunded = min(
                $locked->amount_minor,
                $locked->refunded_amount_minor + ($isSuccess && ! $alreadyApplied ? $amountMinor : 0),
            );
            $refunds[$refundId] = ['amount_minor' => $amountMinor, 'status' => $status];
            $metadata['provider_refunds'] = $refunds;
            $locked->update([
                'provider_refund_id' => $refundId,
                'refunded_amount_minor' => $totalRefunded,
                'metadata' => $metadata,
                'status' => match ($status) {
                    'SUCCESS' => $totalRefunded >= $locked->amount_minor ? 'refunded' : 'partially_refunded',
                    'PENDING', 'RECEIVED', 'INITIALIZED' => 'refund_pending',
                    'FAILED' => $locked->failure_reason ? 'refund_required' : 'captured',
                    default => throw new RuntimeException('Cashfree returned an unsupported refund state.'),
                },
            ]);

            if ($isSuccess) {
                $booking = $locked->booking;
                $wasConfirmed = $booking->status === 'confirmed';
                $booking->update(['status' => $totalRefunded >= $locked->amount_minor ? 'refunded' : 'cancelled']);
                $this->inventory->releaseAfterRefund($booking, $wasConfirmed);
            }
            if ($status === 'SUCCESS') {
                $this->refundLedger->recordProviderRefund($locked->fresh(), $amountMinor);
            }
        });
    }

    private function markCaptured(PaymentTransaction $transaction, string $paymentId, ?string $method): string
    {
        return DB::transaction(function () use ($transaction, $paymentId, $method): string {
            $locked = PaymentTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            if (in_array($locked->status, ['captured', 'refund_required', 'refund_pending', 'refunded', 'partially_refunded'], true)) {
                return $locked->status === 'refund_required' ? 'refund_required' : 'captured';
            }
            $booking = Booking::query()->lockForUpdate()->findOrFail($locked->booking_id);
            $refundReason = null;
            if ($booking->status !== 'pending') {
                $refundReason = 'Cashfree payment captured after booking was no longer payable; refund review required.';
            } elseif ($booking->type === 'hotel' && ! $this->hotelReservations->confirmForBooking($booking)) {
                $refundReason = 'Hotel room capacity changed before payment confirmation; refund review required.';
            } elseif (in_array($booking->type, ['vip_darshan', 'vvip_darshan', 'online_darshan'], true)) {
                $slot = TempleSlot::query()->lockForUpdate()->find((int) ($booking->details['slot_id'] ?? 0));
                if (
                    ! $slot || ! $slot->is_active
                    || $slot->slot_date->toDateString() < today()->toDateString()
                    || $slot->booked_count >= $slot->quota
                ) {
                    $refundReason = 'Cashfree payment captured after Darshan capacity was exhausted; refund review required.';
                } else {
                    $slot->increment('booked_count');
                }
            }

            $locked->update([
                'provider_payment_id' => $paymentId,
                'payment_method' => $method,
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

    private function request(string $method, string $path, array $body, array $config, ?string $idempotencyKey = null): array
    {
        try {
            $request = Http::acceptJson()
                ->withHeaders([
                    'x-client-id' => $config['app_id'],
                    'x-client-secret' => $config['secret_key'],
                    'x-api-version' => $config['api_version'],
                ])
                ->timeout(20);
            if ($idempotencyKey) {
                $request = $request->withHeader('x-idempotency-key', $idempotencyKey);
            }
            $url = $this->baseUrl($config['environment']).$path;
            $response = $method === 'GET' ? $request->get($url) : $request->asJson()->post($url, $body);
        } catch (ConnectionException $exception) {
            report($exception);
            throw new RuntimeException('Cashfree is temporarily unavailable.');
        }

        if (! $response->successful() || ! is_array($response->json())) {
            logger()->warning('Cashfree API request failed.', ['http_status' => $response->status(), 'path' => $path]);
            throw new RuntimeException('Cashfree request failed. Please retry later.');
        }

        return $response->json();
    }

    private function credentials(): array
    {
        $config = config('services.payments.cashfree');
        foreach (['app_id', 'secret_key', 'api_version', 'environment', 'webhook_secret'] as $required) {
            if (! is_string($config[$required] ?? null) || trim($config[$required]) === '') {
                throw new RuntimeException('Cashfree server credentials are not configured.');
            }
        }
        $this->baseUrl($config['environment']);

        return $config;
    }

    private function baseUrl(string $environment): string
    {
        return match ($environment) {
            'sandbox' => 'https://sandbox.cashfree.com/pg',
            'production' => 'https://api.cashfree.com/pg',
            default => throw new RuntimeException('Cashfree environment must be sandbox or production.'),
        };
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
