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

class RazorpayPaymentService
{
    public function __construct(
        private readonly QrTokenService $qrTokens,
        private readonly HotelReservationService $hotelReservations,
        private readonly BookingInventoryService $inventory,
        private readonly RefundReconciliationService $refundLedger,
    ) {}

    public function createOrder(Booking $booking): PaymentTransaction
    {
        $credentials = $this->credentials();
        $transaction = DB::transaction(function () use ($booking): PaymentTransaction {
            $lockedBooking = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            if ($lockedBooking->status !== 'pending' || $lockedBooking->currency !== 'INR') {
                throw new RuntimeException('Only pending INR bookings can be paid online.');
            }

            $amountMinor = $this->toMinorUnits((string) $lockedBooking->total_amount);
            if ($amountMinor < 100) {
                throw new RuntimeException('Razorpay orders must be at least ₹1.00.');
            }

            $transaction = $lockedBooking->paymentTransactions()->first();
            if ($transaction && in_array($transaction->status, ['captured', 'refund_required', 'refund_requested', 'refund_pending', 'refunded', 'partially_refunded'], true)) {
                throw new RuntimeException('This booking already has a completed payment.');
            }
            if ($transaction && $transaction->status === 'creating') {
                throw new RuntimeException('A payment order is already being created for this booking.');
            }
            if ($transaction && $transaction->provider !== 'razorpay' && $transaction->status !== 'failed') {
                throw new RuntimeException('Another payment provider already has an active order for this booking.');
            }
            if ($transaction && $transaction->provider === 'razorpay' && $transaction->status === 'created' && $transaction->provider_order_id) {
                return $transaction;
            }

            $attributes = [
                'user_id' => $lockedBooking->user_id,
                'provider' => 'razorpay',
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
            $response = Http::acceptJson()
                ->asJson()
                ->withBasicAuth($credentials['key_id'], $credentials['key_secret'])
                ->timeout(15)
                ->post(rtrim($credentials['base_url'], '/').'/orders', [
                    'amount' => $transaction->amount_minor,
                    'currency' => $transaction->currency,
                    'receipt' => $transaction->merchant_reference,
                    'notes' => [
                        'booking_reference' => $transaction->booking->reference,
                        'user_id' => (string) $transaction->user_id,
                    ],
                ]);
        } catch (ConnectionException $exception) {
            $transaction->update(['status' => 'failed', 'failure_reason' => 'Razorpay connection failed.']);
            report($exception);
            throw new RuntimeException('Payment provider is temporarily unavailable. Please try again.');
        }

        $orderId = $response->json('id');
        if (! $response->successful() || ! is_string($orderId) || ! str_starts_with($orderId, 'order_')) {
            $transaction->update(['status' => 'failed', 'failure_reason' => 'Razorpay order creation failed.']);
            logger()->warning('Razorpay order creation failed.', [
                'merchant_reference' => $transaction->merchant_reference,
                'http_status' => $response->status(),
            ]);
            throw new RuntimeException('Payment provider could not create an order. Please try again.');
        }

        $transaction->update(['provider_order_id' => $orderId, 'status' => 'created']);

        return $transaction->fresh();
    }

    public function verifyCheckout(
        PaymentTransaction $transaction,
        string $paymentId,
        string $signature,
    ): string {
        $credentials = $this->credentials();
        $expected = hash_hmac(
            'sha256',
            $transaction->provider_order_id.'|'.$paymentId,
            $credentials['key_secret'],
        );
        if (! hash_equals($expected, $signature)) {
            throw new RuntimeException('Payment signature verification failed.');
        }

        $payment = $this->apiRequest('GET', '/payments/'.rawurlencode($paymentId), $credentials);
        if (
            ($payment['id'] ?? null) !== $paymentId
            || ($payment['order_id'] ?? null) !== $transaction->provider_order_id
            || (int) ($payment['amount'] ?? 0) !== $transaction->amount_minor
            || ($payment['currency'] ?? null) !== $transaction->currency
            || (($payment['status'] ?? null) !== 'captured' && ($payment['captured'] ?? false) !== true)
        ) {
            throw new RuntimeException('Payment is not captured for the expected amount and order.');
        }

        return $this->markCaptured($transaction, $payment);
    }

    public function verifyWebhookAndProcess(string $rawBody, string $signature, string $eventId): bool
    {
        $secret = config('services.payments.razorpay.webhook_secret');
        if (! is_string($secret) || $secret === '') {
            throw new RuntimeException('Razorpay webhook verification is not configured.');
        }

        $expected = hash_hmac('sha256', $rawBody, $secret);
        if (! hash_equals($expected, $signature)) {
            throw new InvalidPaymentWebhookException('Razorpay webhook signature verification failed.');
        }

        $payload = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        $eventType = $payload['event'] ?? null;
        if (! is_string($eventType)) {
            throw new InvalidPaymentWebhookException('Razorpay webhook event is missing.');
        }

        return DB::transaction(function () use ($eventId, $eventType, $payload, $rawBody): bool {
            $inserted = PaymentWebhookEvent::query()->insertOrIgnore([
                'provider' => 'razorpay',
                'event_id' => $eventId,
                'event_type' => $eventType,
                'payload_hash' => hash('sha256', $rawBody),
                'processed_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if (! $inserted) {
                return false;
            }

            if ($eventType === 'payment.captured') {
                $payment = $payload['payload']['payment']['entity'] ?? null;
                if (is_array($payment)) {
                    $transaction = PaymentTransaction::query()
                        ->where('provider', 'razorpay')
                        ->where('provider_order_id', $payment['order_id'] ?? '')
                        ->first();
                    if ($transaction) {
                        $this->assertPaymentMatches($transaction, $payment);
                        $this->markCaptured($transaction, $payment);
                    }
                }
            } elseif ($eventType === 'payment.failed') {
                $payment = $payload['payload']['payment']['entity'] ?? null;
                if (is_array($payment)) {
                    PaymentTransaction::query()
                        ->where('provider', 'razorpay')
                        ->where('provider_order_id', $payment['order_id'] ?? '')
                        ->whereNotIn('status', ['captured', 'refund_pending', 'refunded'])
                        ->update([
                            'status' => 'failed',
                            'failure_reason' => 'Razorpay reported a failed payment.',
                            'updated_at' => now(),
                        ]);
                }
            } elseif ($eventType === 'refund.processed') {
                $refund = $payload['payload']['refund']['entity'] ?? null;
                if (is_array($refund) && is_string($refund['payment_id'] ?? null)) {
                    $transaction = PaymentTransaction::query()
                        ->where('provider', 'razorpay')
                        ->where('provider_payment_id', $refund['payment_id'])
                        ->lockForUpdate()
                        ->first();
                    if ($transaction && is_string($refund['id'] ?? null)) {
                        $refunded = (int) ($refund['amount'] ?? 0);
                        $metadata = $transaction->metadata ?? [];
                        $refunds = $metadata['provider_refunds'] ?? [];
                        $priorRefund = $refunds[$refund['id']] ?? null;
                        if (is_array($priorRefund) && (int) ($priorRefund['amount_minor'] ?? 0) !== $refunded) {
                            throw new RuntimeException('Razorpay refund amount changed for an existing refund reference.');
                        }
                        $isProcessed = ($refund['status'] ?? null) === 'processed';
                        $alreadyApplied = is_array($priorRefund) && ($priorRefund['status'] ?? null) === 'processed';
                        $totalRefunded = min(
                            $transaction->amount_minor,
                            $transaction->refunded_amount_minor + ($isProcessed && ! $alreadyApplied ? $refunded : 0),
                        );
                        $refunds[$refund['id']] = ['amount_minor' => $refunded, 'status' => (string) ($refund['status'] ?? '')];
                        $metadata['provider_refunds'] = $refunds;
                        $transaction->update([
                            'provider_refund_id' => $refund['id'],
                            'refunded_amount_minor' => $totalRefunded,
                            'metadata' => $metadata,
                            'status' => $isProcessed
                                ? ($totalRefunded >= $transaction->amount_minor ? 'refunded' : 'partially_refunded')
                                : 'refund_pending',
                        ]);
                        if ($isProcessed) {
                            $booking = $transaction->booking;
                            $wasConfirmed = $booking->status === 'confirmed';
                            $booking->update(['status' => $totalRefunded >= $transaction->amount_minor ? 'refunded' : 'cancelled']);
                            $this->inventory->releaseAfterRefund($booking, $wasConfirmed);
                        }
                        $this->refundLedger->recordProviderRefund(
                            $transaction->fresh(),
                            $refunded,
                            ($refund['status'] ?? null) === 'processed' ? 'completed' : 'pending',
                        );
                    }
                }
            }

            PaymentWebhookEvent::query()->where('provider', 'razorpay')->where('event_id', $eventId)
                ->update(['processed_at' => now(), 'updated_at' => now()]);

            return true;
        });
    }

    public function refund(PaymentTransaction $transaction, ?int $amountMinor = null): array
    {
        $credentials = $this->credentials();
        $previousStatus = null;
        $locked = DB::transaction(function () use ($transaction, $amountMinor, &$previousStatus): PaymentTransaction {
            $current = PaymentTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            if (
                $current->provider !== 'razorpay'
                || ! in_array($current->status, ['captured', 'refund_required'], true)
                || ! $current->provider_payment_id
            ) {
                throw new RuntimeException('Only captured Razorpay payments requiring refund can be refunded.');
            }

            $previousStatus = $current->status;
            $amountMinor = $amountMinor ?? ($current->amount_minor - $current->refunded_amount_minor);
            if ($amountMinor < 1 || $amountMinor > $current->amount_minor - $current->refunded_amount_minor) {
                throw new RuntimeException('The requested Razorpay refund amount is invalid.');
            }
            $current->update([
                'status' => 'refund_requested',
                'metadata' => array_merge($current->metadata ?? [], ['requested_refund_amount_minor' => $amountMinor]),
            ]);

            return $current->fresh();
        });
        $requestedAmount = (int) ($locked->metadata['requested_refund_amount_minor'] ?? 0);

        try {
            $refund = $this->apiRequest(
                'POST',
                '/payments/'.rawurlencode($locked->provider_payment_id).'/refund',
                $credentials,
                [
                    'amount' => $requestedAmount,
                    'notes' => ['booking_reference' => $locked->booking->reference],
                ],
            );
        } catch (RuntimeException $exception) {
            $locked->update(['status' => $previousStatus]);
            throw $exception;
        }

        if (! is_string($refund['id'] ?? null) || (int) ($refund['amount'] ?? 0) !== $requestedAmount) {
            $locked->update(['status' => $previousStatus]);
            throw new RuntimeException('Razorpay did not return a refund reference.');
        }

        $isProcessed = ($refund['status'] ?? null) === 'processed';
        $totalRefunded = $locked->refunded_amount_minor + ($isProcessed ? $requestedAmount : 0);
        $metadata = $locked->metadata ?? [];
        $refunds = $metadata['provider_refunds'] ?? [];
        $refunds[$refund['id']] = ['amount_minor' => $requestedAmount, 'status' => (string) ($refund['status'] ?? '')];
        $metadata['provider_refunds'] = $refunds;
        $locked->update([
            'provider_refund_id' => $refund['id'],
            'status' => $isProcessed
                ? ($totalRefunded >= $locked->amount_minor ? 'refunded' : 'partially_refunded')
                : 'refund_pending',
            'refunded_amount_minor' => $totalRefunded,
            'metadata' => $metadata,
        ]);
        if ($isProcessed) {
            $booking = $locked->booking;
            $wasConfirmed = $booking->status === 'confirmed';
            $booking->update(['status' => $totalRefunded >= $locked->amount_minor ? 'refunded' : 'cancelled']);
            $this->inventory->releaseAfterRefund($booking, $wasConfirmed);
        }
        $this->refundLedger->recordProviderRefund(
            $locked->fresh(),
            $requestedAmount,
            $isProcessed ? 'completed' : 'pending',
        );

        return $refund;
    }

    private function markCaptured(PaymentTransaction $transaction, array $payment): string
    {
        return DB::transaction(function () use ($transaction, $payment): string {
            $locked = PaymentTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            if (in_array($locked->status, ['captured', 'refund_required', 'refund_pending', 'refunded', 'partially_refunded'], true)) {
                return $locked->status === 'refund_required' ? 'refund_required' : 'captured';
            }
            $this->assertPaymentMatches($locked, $payment);

            $booking = Booking::query()->lockForUpdate()->findOrFail($locked->booking_id);
            if ($booking->status !== 'pending') {
                $locked->update([
                    'provider_payment_id' => $payment['id'],
                    'payment_method' => $payment['method'] ?? null,
                    'status' => 'refund_required',
                    'captured_at' => now(),
                    'failure_reason' => 'Payment captured after the booking was no longer payable; refund review required.',
                ]);

                return 'refund_required';
            }

            $refundReason = null;
            if ($booking->type === 'hotel' && ! $this->hotelReservations->confirmForBooking($booking)) {
                $refundReason = 'Hotel room capacity changed before payment confirmation; refund review required.';
            } elseif (in_array($booking->type, ['vip_darshan', 'vvip_darshan', 'online_darshan'], true)) {
                $slotId = (int) ($booking->details['slot_id'] ?? 0);
                $slot = TempleSlot::query()->lockForUpdate()->find($slotId);
                if (
                    ! $slot
                    || ! $slot->is_active
                    || $slot->slot_date->toDateString() < today()->toDateString()
                    || $slot->booked_count >= $slot->quota
                ) {
                    $refundReason = 'Payment captured after Darshan capacity was exhausted; refund review required.';
                } else {
                    $slot->increment('booked_count');
                }
            }

            if ($refundReason) {
                $locked->update([
                    'provider_payment_id' => $payment['id'],
                    'payment_method' => $payment['method'] ?? null,
                    'status' => 'refund_required',
                    'captured_at' => now(),
                    'failure_reason' => $refundReason,
                ]);

                return 'refund_required';
            }

            $isTravelBooking = in_array($booking->type, ['flight', 'rail', 'bus'], true);
            $booking->update(['status' => $isTravelBooking ? 'pnr_pending' : 'confirmed']);
            $locked->update([
                'provider_payment_id' => $payment['id'],
                'payment_method' => $payment['method'] ?? null,
                'status' => 'captured',
                'captured_at' => now(),
                'failure_reason' => null,
            ]);
            if (! $isTravelBooking) {
                $this->qrTokens->issue($booking);
            } else {
                DB::afterCommit(fn () => FulfillTravelBookingJob::dispatch($booking->id));
            }
            $cashbackPercent = (float) config('services.payments.cashback_percent', 0);
            if ($locked->provider === 'razorpay' && $cashbackPercent > 0 && $cashbackPercent <= 100) {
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

    private function assertPaymentMatches(PaymentTransaction $transaction, array $payment): void
    {
        if (
            ($payment['order_id'] ?? null) !== $transaction->provider_order_id
            || ! is_string($payment['id'] ?? null)
            || (int) ($payment['amount'] ?? 0) !== $transaction->amount_minor
            || ($payment['currency'] ?? null) !== $transaction->currency
            || (($payment['status'] ?? null) !== 'captured' && ($payment['captured'] ?? false) !== true)
        ) {
            throw new RuntimeException('Razorpay payment details do not match the stored order.');
        }
    }

    private function apiRequest(string $method, string $path, array $credentials, array $body = []): array
    {
        try {
            $request = Http::acceptJson()
                ->withBasicAuth($credentials['key_id'], $credentials['key_secret'])
                ->timeout(15);
            $response = $method === 'GET'
                ? $request->get(rtrim($credentials['base_url'], '/').$path)
                : $request->asJson()->post(rtrim($credentials['base_url'], '/').$path, $body);
        } catch (ConnectionException $exception) {
            report($exception);
            throw new RuntimeException('Payment provider is temporarily unavailable.');
        }

        if (! $response->successful() || ! is_array($response->json())) {
            logger()->warning('Razorpay API request failed.', ['http_status' => $response->status(), 'path' => $path]);
            throw new RuntimeException('Payment provider request failed. Please retry or contact support.');
        }

        return $response->json();
    }

    private function credentials(): array
    {
        $config = config('services.payments.razorpay');
        foreach (['key_id', 'key_secret', 'base_url'] as $key) {
            if (! is_string($config[$key] ?? null) || trim($config[$key]) === '') {
                throw new RuntimeException('Razorpay server credentials are not configured.');
            }
        }

        return $config;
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
