<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Services\BookingRefundService;
use App\Services\TravelBookingFulfillmentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class BookingDispositionController extends Controller
{
    public function cancel(
        Request $request,
        Booking $booking,
        BookingRefundService $refunds,
        TravelBookingFulfillmentService $travelFulfillment,
    ): RedirectResponse {
        $data = $request->validate(['refund_to' => ['required', 'in:wallet,provider']]);

        try {
            $supplierRefundMinor = null;
            if (in_array($booking->type, ['flight', 'rail', 'bus'], true)
                && $booking->status === 'confirmed') {
                if ($booking->travel_at && $booking->travel_at->isPast()) {
                    throw new RuntimeException('This booking can no longer be cancelled because its journey date has passed.');
                }
                $supplierRefundMinor = $travelFulfillment->cancelWithSupplier($booking);
            } elseif (
                in_array($booking->type, ['flight', 'rail', 'bus'], true)
                && ($booking->details['supplier_cancellation_status'] ?? null) === 'cancelled'
            ) {
                $supplierRefundMinor = (int) ($booking->details['supplier_refund_amount_minor'] ?? 0);
            } elseif (
                in_array($booking->type, ['flight', 'rail', 'bus'], true)
                && ($booking->details['fulfillment_status'] ?? null) === 'processing'
            ) {
                throw new RuntimeException('Supplier ticketing is in progress. Retry cancellation after its status is updated.');
            }

            $status = $refunds->cancel(
                $booking,
                $request->user()->id,
                $data['refund_to'],
                $supplierRefundMinor,
            );
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            return back()->withErrors(['booking' => $exception->getMessage()]);
        }

        return back()->with('status', match ($status) {
            'refunded' => 'Booking cancelled and the refund was completed.',
            'refund_pending' => 'Booking cancellation is recorded; the provider refund is processing.',
            'refund_required' => 'Cancellation is recorded, but the refund needs review. Please contact support.',
            default => 'Booking cancelled.',
        });
    }

    public function reject(Request $request, Booking $booking, BookingRefundService $refunds): RedirectResponse
    {
        try {
            $status = $refunds->reject($booking, 'provider', $request->user()->id);
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            return back()->withErrors(['booking' => $exception->getMessage()]);
        }

        return back()->with('status', match ($status) {
            'refunded' => 'Booking rejected and payment refunded.',
            'refund_pending' => 'Booking rejection is recorded; the provider refund is processing.',
            'refund_required' => 'Booking rejection is recorded, but the refund needs review.',
            default => 'Booking rejected.',
        });
    }
}
