<?php

namespace App\Services;

use App\Models\Booking;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class TravelBookingFulfillmentService
{
    public function __construct(
        private readonly FlightApiService $flights,
        private readonly IrctcRailService $rail,
        private readonly BusApiService $bus,
        private readonly QrTokenService $qrTokens,
    ) {}

    public function fulfill(int $bookingId): string
    {
        $booking = DB::transaction(function () use ($bookingId): ?Booking {
            $locked = Booking::query()->lockForUpdate()->findOrFail($bookingId);
            if ($locked->status === 'confirmed' && $locked->pnr) {
                return null;
            }
            if ($locked->status !== 'pnr_pending' || ! $locked->paymentTransactions()
                ->where('status', 'captured')->exists()) {
                return null;
            }

            $details = $locked->details ?? [];
            $fulfillmentStatus = $details['fulfillment_status'] ?? null;
            if (in_array($fulfillmentStatus, ['processing', 'completed', 'reconciliation_required'], true)) {
                return null;
            }
            if (! $this->configured($details['provider'] ?? null)) {
                $details['fulfillment_status'] = 'waiting_for_credentials';
                $details['fulfillment_message'] = 'Supplier credentials are not configured; ticketing is pending.';
                $locked->update(['details' => $details]);

                return null;
            }

            if (($details['provider'] ?? null) === 'bus'
                && ! is_string($details['hold_expires_at'] ?? null)
                || (($details['provider'] ?? null) === 'bus' && now()->gte($details['hold_expires_at']))) {
                $details['fulfillment_status'] = 'failed';
                $details['fulfillment_message'] = 'The bus seat hold expired before supplier confirmation.';
                $locked->update(['status' => 'refund_required', 'details' => $details]);

                return null;
            }

            $details['fulfillment_status'] = 'processing';
            $details['fulfillment_message'] = null;
            $locked->update(['details' => $details]);

            return $locked->fresh();
        });

        if (! $booking) {
            return Booking::query()->findOrFail($bookingId)->status;
        }

        try {
            $result = match ($booking->details['provider']) {
                'flight' => $this->bookFlight($booking),
                'rail' => $this->bookRail($booking),
                'bus' => $this->bookBus($booking),
                default => throw new RuntimeException('Unsupported travel provider.'),
            };
        } catch (RuntimeException $exception) {
            $this->markNeedsReconciliation($booking, $exception->getMessage());

            return 'pnr_pending';
        }

        if (! $result['success']) {
            $this->markFailed($booking, $result['message']);

            return 'refund_required';
        }

        DB::transaction(function () use ($booking, $result): void {
            $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            $details = array_merge($locked->details ?? [], $result['details']);
            $details['fulfillment_status'] = 'completed';
            $details['fulfillment_message'] = null;
            $locked->update([
                'status' => 'confirmed',
                'pnr' => $result['pnr'],
                'details' => $details,
            ]);
            $this->qrTokens->issue($locked);
        });

        return 'confirmed';
    }

    public function cancelWithSupplier(Booking $booking): int
    {
        [$provider, $reference] = DB::transaction(function () use ($booking): array {
            $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            $details = $locked->details ?? [];
            if (($details['supplier_cancellation_status'] ?? null) === 'cancelled') {
                return [$details['provider'] ?? null, (int) ($details['supplier_refund_amount_minor'] ?? 0)];
            }
            if (in_array($details['supplier_cancellation_status'] ?? null, ['processing', 'reconciliation_required'], true)) {
                throw new RuntimeException('Supplier cancellation is being reconciled. Please contact support before retrying.');
            }
            if ($locked->status !== 'confirmed' || ! $locked->pnr) {
                throw new RuntimeException('A confirmed supplier ticket is required for travel cancellation.');
            }
            $details['supplier_cancellation_status'] = 'processing';
            $locked->update(['details' => $details]);

            return [$details['provider'] ?? null, null];
        });
        if (is_int($reference)) {
            if ($reference < 1) {
                throw new RuntimeException('The supplier cancellation returned no refundable amount; contact support for manual reconciliation.');
            }

            return $reference;
        }

        if (! $this->configured($provider)) {
            $this->markCancellationForReconciliation($booking, 'Supplier credentials are unavailable after ticket issuance.');
            throw new RuntimeException('Supplier cancellation is unavailable until its credentials are configured.');
        }

        try {
            $response = match ($provider) {
                'flight' => $this->flights->cancelOrder((string) ($booking->details['flight_order_id'] ?? '')),
                'rail' => $this->rail->cancelBooking(
                    (string) $booking->pnr,
                    (string) ($booking->details['ticket_number'] ?? ''),
                ),
                'bus' => $this->bus->cancelBooking(
                    (string) $booking->pnr,
                    implode(',', $booking->details['seat_numbers'] ?? []),
                ),
                default => throw new RuntimeException('Supplier cancellation is unavailable for this booking.'),
            };
        } catch (RuntimeException $exception) {
            $this->markCancellationForReconciliation($booking, $exception->getMessage());
            throw $exception;
        }
        $providerStatus = match ($provider) {
            'flight' => $response['status'] ?? null,
            'rail' => $response['status'] ?? null,
            'bus' => $response['result']['status'] ?? null,
        };
        if (! in_array(strtoupper((string) $providerStatus), ['CANCELLED'], true)) {
            $this->markCancellationForReconciliation($booking, 'The supplier did not confirm cancellation.');
            throw new RuntimeException('The travel provider did not confirm cancellation. The booking remains active.');
        }

        $refundAmount = match ($provider) {
            'rail' => $response['refundAmount'] ?? null,
            'bus' => $response['result']['refund_amount'] ?? null,
            'flight' => $booking->total_amount,
        };
        if (! is_numeric($refundAmount) || (float) $refundAmount < 0 || (float) $refundAmount > (float) $booking->total_amount) {
            $this->markCancellationForReconciliation($booking, 'The supplier returned an invalid cancellation refund amount.');
            throw new RuntimeException('The travel provider returned an invalid cancellation refund amount.');
        }
        $refundMinor = (int) round((float) $refundAmount * 100);
        DB::transaction(function () use ($booking, $refundMinor): void {
            $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            $details = $locked->details ?? [];
            $details['supplier_cancellation_status'] = 'cancelled';
            $details['supplier_refund_amount_minor'] = $refundMinor;
            $details['supplier_cancelled_at'] = now()->toIso8601String();
            $locked->update(['details' => $details]);
        });

        return $refundMinor;
    }

    private function markCancellationForReconciliation(Booking $booking, string $reason): void
    {
        DB::transaction(function () use ($booking, $reason): void {
            $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            $details = $locked->details ?? [];
            $details['supplier_cancellation_status'] = 'reconciliation_required';
            $details['supplier_cancellation_message'] = $reason;
            $locked->update(['details' => $details]);
        });
        logger()->error('Travel supplier cancellation requires reconciliation.', [
            'booking_reference' => $booking->reference,
            'provider' => $booking->details['provider'] ?? null,
            'reason' => $reason,
        ]);
    }

    private function bookFlight(Booking $booking): array
    {
        $response = $this->flights->createOrder(
            $booking->details['priced_offer'],
            $booking->details['travelers'],
        );
        $order = $response['data'] ?? [];
        $pnr = $order['associatedRecords'][0]['reference'] ?? null;
        $orderId = $order['id'] ?? null;
        if (! is_string($pnr) || $pnr === '' || ! is_string($orderId) || $orderId === '') {
            return ['success' => false, 'message' => 'Amadeus did not return a flight order and PNR.'];
        }

        return [
            'success' => true,
            'pnr' => $pnr,
            'details' => ['flight_order_id' => $orderId, 'supplier_order' => $order],
        ];
    }

    private function bookRail(Booking $booking): array
    {
        $response = $this->rail->createBooking($booking->details['request']);
        $pnr = $response['pnr'] ?? null;
        $ticketNumber = $response['ticketNumber'] ?? null;
        $paidAmount = (int) round((float) $booking->total_amount * 100);
        $chargedAmount = is_numeric($response['totalCharged'] ?? null)
            ? (int) round((float) $response['totalCharged'] * 100)
            : null;
        if (
            ($response['status'] ?? null) !== 'BOOKED'
            || ! is_string($pnr) || $pnr === ''
            || ! is_string($ticketNumber) || $ticketNumber === ''
        ) {
            return ['success' => false, 'message' => 'Rail provider did not issue a confirmed PNR and ticket number.'];
        }
        if ($chargedAmount !== $paidAmount) {
            return ['success' => false, 'message' => 'Rail provider fare differs from the amount captured by SabDone.'];
        }

        return [
            'success' => true,
            'pnr' => $pnr,
            'details' => ['ticket_number' => $ticketNumber, 'supplier_booking' => $response],
        ];
    }

    private function bookBus(Booking $booking): array
    {
        $pnr = $booking->details['pnr'] ?? null;
        if (! is_string($pnr) || $pnr === '') {
            return ['success' => false, 'message' => 'The bus provider hold did not include a PNR.'];
        }
        $response = $this->bus->confirmBooking($pnr, $booking->details['confirm_request'] ?? []);
        $ticket = $response['result']['ticket_details'] ?? [];
        $paidAmount = (int) round((float) $booking->total_amount * 100);
        $confirmedAmount = is_numeric($ticket['total_fare'] ?? null)
            ? (int) round((float) $ticket['total_fare'] * 100)
            : null;
        if (strcasecmp((string) ($ticket['status'] ?? ''), 'Confirmed') !== 0) {
            return ['success' => false, 'message' => 'Bus provider did not confirm the held seat.'];
        }
        if ($confirmedAmount !== $paidAmount) {
            return ['success' => false, 'message' => 'Bus provider fare differs from the amount captured by SabDone.'];
        }

        return [
            'success' => true,
            'pnr' => $pnr,
            'details' => ['supplier_booking' => $ticket],
        ];
    }

    private function configured(mixed $provider): bool
    {
        if ($provider === 'bus') {
            $baseUrl = config('services.travel.bus.base_url');
            $username = config('services.travel.bus.username') ?? config('services.travel.bus.consumer_key');
            $password = config('services.travel.bus.password') ?? config('services.travel.bus.consumer_secret');

            return is_string($baseUrl) && trim($baseUrl) !== ''
                && is_string($username) && trim($username) !== ''
                && is_string($password) && trim($password) !== '';
        }

        $required = match ($provider) {
            'flight' => ['travel.flight.base_url', 'travel.flight.api_key', 'travel.flight.api_secret'],
            'rail' => ['travel.rail.base_url', 'travel.rail.client_id', 'travel.rail.client_secret', 'travel.rail.agent_id'],
            default => [],
        };

        return $required !== [] && collect($required)->every(function (string $key): bool {
            $value = config('services.'.$key);

            return is_string($value) && trim($value) !== '';
        });
    }

    private function markFailed(Booking $booking, string $message): void
    {
        DB::transaction(function () use ($booking, $message): void {
            $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            $details = $locked->details ?? [];
            $details['fulfillment_status'] = 'failed';
            $details['fulfillment_message'] = $message;
            $locked->update(['status' => 'refund_required', 'details' => $details]);
        });
    }

    private function markNeedsReconciliation(Booking $booking, string $message): void
    {
        DB::transaction(function () use ($booking, $message): void {
            $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            $details = $locked->details ?? [];
            $details['fulfillment_status'] = 'reconciliation_required';
            $details['fulfillment_message'] = $message;
            $locked->update(['status' => 'pnr_pending', 'details' => $details]);
        });
        logger()->error('Travel supplier fulfillment requires reconciliation.', [
            'booking_reference' => $booking->reference,
            'provider' => $booking->details['provider'] ?? null,
            'reason' => $message,
        ]);
    }
}
