<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidPaymentWebhookException;
use App\Jobs\FulfillTravelBookingJob;
use App\Models\Booking;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\TempleSlot;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\BookingInventoryService;
use App\Services\CashfreePaymentService;
use App\Services\HotelReservationService;
use App\Services\PaymentGatewayManager;
use App\Services\PhonePePaymentService;
use App\Services\QrTokenService;
use App\Services\RazorpayPaymentService;
use App\Services\TravelBookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class PaymentController extends Controller
{
    public function createCashfreeOrder(
        Request $request,
        CashfreePaymentService $payments,
        PaymentGatewayManager $gateways,
        TravelBookingService $travelBookings,
    ): JsonResponse {
        if (
            ! $gateways->configured('cashfree')
            || ! PaymentGateway::query()->where('provider', 'cashfree')->where('is_active', true)->exists()
        ) {
            return response()->json(['message' => 'Cashfree checkout is not the active configured gateway.'], 503);
        }

        $validated = $request->validate(['booking_id' => ['required', 'integer', 'exists:bookings,id']]);
        $booking = Booking::query()
            ->whereKey($validated['booking_id'])
            ->where('user_id', $request->user()->id)
            ->firstOrFail();
        if (! $travelBookings->holdIsValid($booking)) {
            return response()->json(['message' => 'The supplier seat hold expired. Search again to reserve another seat.'], 422);
        }

        try {
            $transaction = $payments->createOrder($booking);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'transaction_id' => $transaction->id,
            'payment_session_id' => $transaction->metadata['payment_session_id'],
            'environment' => config('services.payments.cashfree.environment'),
        ]);
    }

    public function verifyCashfreePayment(Request $request, CashfreePaymentService $payments): JsonResponse
    {
        $validated = $request->validate(['transaction_id' => ['required', 'integer', 'exists:payment_transactions,id']]);
        $transaction = PaymentTransaction::query()
            ->whereKey($validated['transaction_id'])
            ->where('provider', 'cashfree')
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        try {
            $status = $payments->verify($transaction);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['redirect' => route('account'), 'status' => $status], $status === 'pending' ? 202 : 200);
    }

    public function createRazorpayOrder(
        Request $request,
        RazorpayPaymentService $payments,
        PaymentGatewayManager $gateways,
        TravelBookingService $travelBookings,
    ): JsonResponse {
        if (
            ! $gateways->configured('razorpay')
            || ! PaymentGateway::query()->where('provider', 'razorpay')->where('is_active', true)->exists()
        ) {
            return response()->json(['message' => 'Razorpay checkout is not the active configured gateway.'], 503);
        }

        $validated = $request->validate(['booking_id' => ['required', 'integer', 'exists:bookings,id']]);
        $booking = Booking::query()
            ->whereKey($validated['booking_id'])
            ->where('user_id', $request->user()->id)
            ->firstOrFail();
        if (! $travelBookings->holdIsValid($booking)) {
            return response()->json(['message' => 'The supplier seat hold expired. Search again to reserve another seat.'], 422);
        }

        try {
            $transaction = $payments->createOrder($booking);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'key' => config('services.payments.razorpay.key_id'),
            'order_id' => $transaction->provider_order_id,
            'amount' => $transaction->amount_minor,
            'currency' => $transaction->currency,
            'name' => config('app.name'),
            'description' => $booking->title,
            'booking_reference' => $booking->reference,
        ]);
    }

    public function verifyRazorpayPayment(Request $request, RazorpayPaymentService $payments): JsonResponse
    {
        $validated = $request->validate([
            'razorpay_order_id' => ['required', 'string', 'max:80'],
            'razorpay_payment_id' => ['required', 'string', 'max:80'],
            'razorpay_signature' => ['required', 'string', 'size:64'],
        ]);
        $transaction = PaymentTransaction::query()
            ->where('provider', 'razorpay')
            ->where('provider_order_id', $validated['razorpay_order_id'])
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        try {
            $status = $payments->verifyCheckout(
                $transaction,
                $validated['razorpay_payment_id'],
                $validated['razorpay_signature'],
            );
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['redirect' => route('account'), 'status' => $status]);
    }

    public function createPhonePeOrder(
        Request $request,
        PhonePePaymentService $payments,
        PaymentGatewayManager $gateways,
        TravelBookingService $travelBookings,
    ): JsonResponse {
        if (
            ! $gateways->configured('phonepe')
            || ! PaymentGateway::query()->where('provider', 'phonepe')->where('is_active', true)->exists()
        ) {
            return response()->json(['message' => 'PhonePe checkout is not the active configured gateway.'], 503);
        }

        $validated = $request->validate(['booking_id' => ['required', 'integer', 'exists:bookings,id']]);
        $booking = Booking::query()
            ->whereKey($validated['booking_id'])
            ->where('user_id', $request->user()->id)
            ->firstOrFail();
        if (! $travelBookings->holdIsValid($booking)) {
            return response()->json(['message' => 'The supplier seat hold expired. Search again to reserve another seat.'], 422);
        }

        try {
            $transaction = $payments->createOrder($booking);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'transaction_id' => $transaction->id,
            'merchant_order_id' => $transaction->merchant_reference,
            'redirect_url' => $transaction->metadata['checkout_url'] ?? null,
        ]);
    }

    public function verifyPhonePePayment(Request $request, PhonePePaymentService $payments): JsonResponse
    {
        $validated = $request->validate(['transaction_id' => ['required', 'integer', 'exists:payment_transactions,id']]);
        $transaction = PaymentTransaction::query()
            ->whereKey($validated['transaction_id'])
            ->where('provider', 'phonepe')
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        try {
            $status = $payments->verify($transaction);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['redirect' => route('account'), 'status' => $status], $status === 'pending' ? 202 : 200);
    }

    public function payWithWallet(
        Request $request,
        HotelReservationService $hotelReservations,
        TravelBookingService $travelBookings,
    ): RedirectResponse {
        $validated = $request->validate(['booking_id' => ['required', 'integer', 'exists:bookings,id']]);
        DB::transaction(function () use ($validated, $request, $hotelReservations, $travelBookings): void {
            $booking = Booking::query()->whereKey($validated['booking_id'])->lockForUpdate()->firstOrFail();
            abort_unless($booking->user_id === $request->user()->id, 404);
            abort_unless(
                $booking->status === 'pending' && $booking->currency === 'INR',
                422,
                'This booking cannot be paid from the wallet.',
            );
            $transaction = $booking->paymentTransactions()->first();
            abort_if(
                $transaction && $transaction->status !== 'failed',
                409,
                'An active or completed payment attempt already exists for this booking.',
            );
            $amount = (float) $booking->total_amount;
            abort_if($amount < 1, 422, 'The wallet payment amount is invalid.');
            abort_unless($travelBookings->holdIsValid($booking), 422, 'The supplier seat hold expired. Search again to reserve another seat.');

            if (in_array($booking->type, ['vip_darshan', 'vvip_darshan', 'online_darshan'], true)) {
                $slot = TempleSlot::query()->lockForUpdate()->find((int) ($booking->details['slot_id'] ?? 0));
                abort_unless(
                    $slot
                        && $slot->is_active
                        && $slot->slot_date->toDateString() >= today()->toDateString()
                        && $slot->booked_count < $slot->quota,
                    422,
                    'Darshan capacity is no longer available.',
                );
                $slot->increment('booked_count');
            }

            $wallet = Wallet::query()->firstOrCreate(['user_id' => $booking->user_id]);
            $wallet = Wallet::query()->lockForUpdate()->findOrFail($wallet->id);
            abort_if((float) $wallet->balance < $amount, 422, 'Your SabDone Wallet balance is insufficient.');
            abort_unless($hotelReservations->confirmForBooking($booking), 422, 'Hotel inventory is no longer available for these dates.');

            $minorUnits = (int) round($amount * 100);
            $wallet->decrement('balance', number_format($minorUnits / 100, 2, '.', ''));
            WalletTransaction::create([
                'wallet_id' => $wallet->id,
                'type' => 'debit',
                'amount' => number_format($minorUnits / 100, 2, '.', ''),
                'reference' => 'booking:'.$booking->reference,
                'description' => 'Payment for booking '.$booking->reference,
                'status' => 'completed',
            ]);

            $attributes = [
                'user_id' => $booking->user_id,
                'provider' => 'wallet',
                'merchant_reference' => 'SDW'.Str::upper(Str::random(24)),
                'provider_order_id' => null,
                'provider_payment_id' => null,
                'provider_refund_id' => null,
                'amount_minor' => $minorUnits,
                'refunded_amount_minor' => 0,
                'currency' => $booking->currency,
                'status' => 'captured',
                'payment_method' => 'wallet',
                'captured_at' => now(),
                'metadata' => [],
            ];
            if ($transaction) {
                $transaction->update($attributes);
            } else {
                $booking->paymentTransactions()->create($attributes);
            }

            $isTravelBooking = in_array($booking->type, ['flight', 'rail', 'bus'], true);
            $booking->update(['status' => $isTravelBooking ? 'pnr_pending' : 'confirmed']);
            if ($isTravelBooking) {
                DB::afterCommit(fn () => FulfillTravelBookingJob::dispatch($booking->id));
            } else {
                app(QrTokenService::class)->issue($booking);
            }
        });

        return redirect()->route('account')->with('status', 'Wallet payment completed and booking confirmed.');
    }

    public function razorpayWebhook(Request $request, RazorpayPaymentService $payments): JsonResponse
    {
        $signature = $request->header('X-Razorpay-Signature');
        $eventId = $request->header('x-razorpay-event-id');
        if (! is_string($signature) || ! is_string($eventId) || $eventId === '' || strlen($eventId) > 160) {
            return response()->json(['message' => 'Required webhook headers are missing.'], 400);
        }

        try {
            $processed = $payments->verifyWebhookAndProcess($request->getContent(), $signature, $eventId);
        } catch (\JsonException|InvalidPaymentWebhookException $exception) {
            logger()->warning('Razorpay webhook could not be processed.', [
                'event_id' => $eventId,
                'reason' => $exception->getMessage(),
            ]);

            return response()->json(['message' => 'Webhook verification or processing failed.'], 400);
        } catch (RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => 'Webhook processing failed; provider should retry.'], 500);
        }

        return response()->json(['received' => true, 'duplicate' => ! $processed]);
    }

    public function phonePeWebhook(Request $request, PhonePePaymentService $payments): JsonResponse
    {
        $signature = $request->header('Authorization');
        if (! is_string($signature) || $signature === '') {
            return response()->json(['message' => 'PhonePe Authorization header is missing.'], 400);
        }

        try {
            $processed = $payments->processWebhook($request->getContent(), $signature);
        } catch (\JsonException|InvalidPaymentWebhookException $exception) {
            return response()->json(['message' => 'PhonePe webhook payload is invalid.'], 400);
        } catch (RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => 'PhonePe webhook processing failed; provider should retry.'], 500);
        }

        return response()->json(['received' => true, 'duplicate' => ! $processed]);
    }

    public function cashfreeWebhook(Request $request, CashfreePaymentService $payments): JsonResponse
    {
        $timestamp = $request->header('x-webhook-timestamp');
        $signature = $request->header('x-webhook-signature');
        if (! is_string($timestamp) || ! is_string($signature) || $timestamp === '' || $signature === '') {
            return response()->json(['message' => 'Cashfree webhook signature headers are missing.'], 400);
        }

        try {
            $processed = $payments->processWebhook($request->getContent(), $timestamp, $signature);
        } catch (\JsonException|InvalidPaymentWebhookException $exception) {
            logger()->warning('Cashfree webhook could not be verified.', ['reason' => $exception->getMessage()]);

            return response()->json(['message' => 'Cashfree webhook verification failed.'], 400);
        } catch (RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => 'Cashfree webhook processing failed; provider should retry.'], 500);
        }

        return response()->json(['received' => true, 'duplicate' => ! $processed]);
    }

    public function refund(
        PaymentTransaction $transaction,
        RazorpayPaymentService $payments,
        PhonePePaymentService $phonePePayments,
        CashfreePaymentService $cashfreePayments,
        BookingInventoryService $inventory,
    ): JsonResponse {
        $wasConfirmed = $transaction->booking->status === 'confirmed';
        try {
            $refund = match ($transaction->provider) {
                'razorpay' => $payments->refund($transaction),
                'phonepe' => $phonePePayments->refund($transaction),
                'cashfree' => $cashfreePayments->refund($transaction),
                default => throw new RuntimeException('Refunds are not available for this payment provider.'),
            };
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $transaction->refresh();
        $booking = $transaction->booking;
        if ($transaction->status === 'refunded') {
            $booking->update(['status' => 'refunded']);
            $inventory->releaseAfterRefund($booking, $wasConfirmed);
        } elseif (in_array($transaction->status, ['refund_pending', 'refund_requested'], true)) {
            $booking->update(['status' => 'refund_pending']);
        }

        return response()->json([
            'refund_id' => $refund['id'] ?? $refund['refundId'] ?? $refund['cf_refund_id'] ?? null,
            'status' => $refund['status'] ?? $refund['state'] ?? $refund['refund_status'] ?? 'pending',
        ]);
    }
}
