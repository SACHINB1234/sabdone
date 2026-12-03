<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Hotel;
use App\Models\PaymentTransaction;
use App\Models\TempleSlot;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BookingRefundService
{
    public function __construct(
        private readonly RazorpayPaymentService $razorpay,
        private readonly CashfreePaymentService $cashfree,
        private readonly PhonePePaymentService $phonePe,
        private readonly BookingInventoryService $inventory,
    ) {}

    public function cancel(Booking $booking, int $userId, string $destination, ?int $refundAmountMinor = null): string
    {
        return $this->process($booking, $destination, function (Booking $locked) use ($userId): void {
            if ($locked->user_id !== $userId) {
                abort(404);
            }
            if ($locked->travel_at && $locked->travel_at->isPast()) {
                throw new RuntimeException('This booking can no longer be cancelled because its journey date has passed.');
            }
        }, 'cancelled', $refundAmountMinor);
    }

    public function reject(Booking $booking, string $destination, ?int $actorId = null): string
    {
        return $this->process($booking, $destination, function (Booking $locked) use ($actorId): void {
            if ($actorId !== null) {
                $this->authorizeRejection($locked, $actorId);
            }
        }, 'rejected');
    }

    private function process(
        Booking $booking,
        string $destination,
        callable $authorize,
        string $finalWithoutPayment = 'cancelled',
        ?int $refundAmountMinor = null,
    ): string {
        if (! in_array($destination, ['wallet', 'provider'], true)) {
            throw new RuntimeException('Choose a valid refund destination.');
        }

        [$transaction, $wasConfirmed] = DB::transaction(function () use (
            $booking,
            $destination,
            $authorize,
            $finalWithoutPayment,
            $refundAmountMinor,
        ): array {
            $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            $authorize($locked);

            if (! in_array($locked->status, ['pending', 'confirmed', 'pnr_pending', 'refund_required', 'refund_pending'], true)) {
                if ($locked->status === 'refunded') {
                    return [null, false];
                }
                throw new RuntimeException('This booking is not eligible for cancellation or rejection.');
            }

            $transaction = $locked->paymentTransactions()->lockForUpdate()->first();
            $wasConfirmed = $locked->status === 'confirmed';
            if ($transaction && in_array($transaction->status, ['refund_requested', 'refund_pending'], true)) {
                return [null, $wasConfirmed];
            }
            $hasCapturedFunds = $transaction && in_array($transaction->status, ['captured', 'refund_required'], true);

            if (! $hasCapturedFunds) {
                $locked->update(['status' => $finalWithoutPayment]);
                $this->releaseInventory($locked, $wasConfirmed);

                return [null, $wasConfirmed];
            }
            if ($refundAmountMinor === 0) {
                $locked->update([
                    'status' => 'cancelled',
                    'details' => array_merge($locked->details ?? [], [
                        'refund_destination' => $destination,
                        'refund_amount_minor' => 0,
                        'refund_completed_at' => now()->toIso8601String(),
                    ]),
                ]);
                $this->releaseInventory($locked, $wasConfirmed);

                return [null, $wasConfirmed];
            }
            $refundAmountMinor = $refundAmountMinor ?? $transaction->amount_minor;
            if ($refundAmountMinor < 1 || $refundAmountMinor > $transaction->amount_minor - $transaction->refunded_amount_minor) {
                throw new RuntimeException('The calculated refund amount is invalid for this payment.');
            }

            $locked->update([
                'status' => 'refund_pending',
                'details' => array_merge($locked->details ?? [], [
                    'refund_destination' => $destination,
                    'refund_requested_at' => now()->toIso8601String(),
                ]),
            ]);

            if ($destination === 'wallet' || $transaction->provider === 'wallet') {
                $this->creditWallet($locked, $transaction, $refundAmountMinor);
                $this->releaseInventory($locked, $wasConfirmed);

                return [null, $wasConfirmed];
            }

            $transaction->update(['status' => 'refund_required']);

            return [$transaction->fresh()->setAttribute('requested_refund_amount_minor', $refundAmountMinor), $wasConfirmed];
        });

        if (! $transaction) {
            return $booking->fresh()->status;
        }

        try {
            match ($transaction->provider) {
                'razorpay' => $this->razorpay->refund($transaction, $transaction->requested_refund_amount_minor),
                'cashfree' => $this->cashfree->refund($transaction, $transaction->requested_refund_amount_minor),
                'phonepe' => $this->phonePe->refund($transaction, $transaction->requested_refund_amount_minor),
                default => throw new RuntimeException('The original payment provider does not support automated refunds.'),
            };
        } catch (RuntimeException $exception) {
            Booking::query()->whereKey($booking->id)->update(['status' => 'refund_required']);
            throw $exception;
        }

        $status = PaymentTransaction::query()->findOrFail($transaction->id)->status;
        Booking::query()->whereKey($booking->id)->update([
            'status' => match ($status) {
                'refunded' => 'refunded',
                'partially_refunded' => 'cancelled',
                default => 'refund_pending',
            },
        ]);
        if (in_array($status, ['refunded', 'partially_refunded'], true)) {
            $this->inventory->releaseAfterRefund($booking, $wasConfirmed);
        }

        return $status;
    }

    private function creditWallet(Booking $booking, PaymentTransaction $transaction, int $refundAmountMinor): void
    {
        $wallet = Wallet::query()->firstOrCreate(['user_id' => $booking->user_id]);
        $wallet = Wallet::query()->lockForUpdate()->findOrFail($wallet->id);
        $amount = number_format($refundAmountMinor / 100, 2, '.', '');
        $reference = 'refund:'.$transaction->merchant_reference;

        if (! WalletTransaction::query()->where('reference', $reference)->exists()) {
            $wallet->increment('balance', $amount);
            $wallet->transactions()->create([
                'type' => 'refund',
                'amount' => $amount,
                'reference' => $reference,
                'description' => 'Wallet refund for booking '.$booking->reference,
                'status' => 'completed',
            ]);
        }

        $transaction->update([
            'status' => $transaction->refunded_amount_minor + $refundAmountMinor >= $transaction->amount_minor
                ? 'refunded'
                : 'partially_refunded',
            'refunded_amount_minor' => $transaction->refunded_amount_minor + $refundAmountMinor,
        ]);
        $booking->update([
            'status' => $transaction->refunded_amount_minor >= $transaction->amount_minor
                ? 'refunded'
                : 'cancelled',
        ]);
    }

    private function releaseInventory(Booking $booking, bool $wasConfirmed): void
    {
        $this->inventory->releaseAfterRefund($booking, $wasConfirmed);
    }

    private function authorizeRejection(Booking $booking, int $actorId): void
    {
        $actor = User::query()->findOrFail($actorId);
        if ($actor->role === 'super_admin' || $actor->role === 'admin') {
            return;
        }

        $authorized = match (true) {
            $booking->type === 'hotel' && $actor->role === 'hotel_owner' => (int) ($booking->details['hotel_id'] ?? 0) > 0
                && Hotel::query()
                    ->whereKey((int) $booking->details['hotel_id'])
                    ->where('owner_user_id', $actorId)
                    ->exists(),
            in_array($booking->type, ['vip_darshan', 'vvip_darshan', 'online_darshan'], true)
                && $actor->role === 'temple_admin' => (int) ($booking->details['slot_id'] ?? 0) > 0
                && TempleSlot::query()->whereKey((int) $booking->details['slot_id'])
                    ->where('destination_id', $actor->parent_entity_id)->exists(),
            default => false,
        };

        abort_unless($authorized, 403);
    }
}
