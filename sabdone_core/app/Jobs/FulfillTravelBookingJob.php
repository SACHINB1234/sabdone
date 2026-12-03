<?php

namespace App\Jobs;

use App\Models\Booking;
use App\Services\BookingRefundService;
use App\Services\TravelBookingFulfillmentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

class FulfillTravelBookingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public readonly int $bookingId)
    {
        $this->afterCommit = true;
    }

    public function handle(
        TravelBookingFulfillmentService $fulfillment,
        BookingRefundService $refunds,
    ): void {
        $status = $fulfillment->fulfill($this->bookingId);
        if ($status !== 'refund_required') {
            return;
        }

        try {
            $refunds->reject(Booking::query()->findOrFail($this->bookingId), 'provider');
        } catch (RuntimeException $exception) {
            logger()->critical('Travel fulfillment failed and automatic refund needs review.', [
                'booking_id' => $this->bookingId,
                'reason' => $exception->getMessage(),
            ]);
        }
    }
}
