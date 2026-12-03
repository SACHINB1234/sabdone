@extends('layouts.app')
@section('title', 'My journeys — SabDone')
@section('content')
<section class="mx-auto max-w-7xl px-4 py-10 md:px-8">
    <div class="flex flex-wrap items-end justify-between gap-4"><div><p class="text-xs font-bold uppercase tracking-widest text-saffron">Your space</p><h1 class="mt-2 text-3xl font-black">Hello, {{ $user->name }}</h1><p class="mt-2 text-sm text-slate-500">Your plans, passes and SabDone Wallet in one place.</p></div><a href="{{ route('search') }}" class="rounded-xl bg-saffron px-5 py-3 font-bold text-white">Plan a journey</a></div>
    @if(session('status'))<p class="mt-6 rounded-xl bg-emerald-50 p-4 text-sm font-semibold text-emerald-800">{{ session('status') }}</p>@endif
    <div class="mt-7 grid gap-4 sm:grid-cols-3">
        <article class="rounded-2xl bg-cosmic p-5 text-white"><p class="text-sm text-white/60">Available wallet</p><p class="mt-2 text-3xl font-black">₹{{ number_format((float)$wallet->balance,2) }}</p></article>
        <article class="rounded-2xl bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Cashback balance</p><p class="mt-2 text-3xl font-black">₹{{ number_format((float)$wallet->cashback_balance,2) }}</p></article>
        <article class="rounded-2xl bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">Journeys booked</p><p class="mt-2 text-3xl font-black">{{ $bookings->total() }}</p></article>
    </div>
    <div class="mt-10 flex items-center justify-between"><h2 class="text-xl font-black">My journeys</h2><a href="{{ route('search') }}" class="text-sm font-bold text-saffron">Discover more →</a></div>
    <div class="mt-4 grid gap-3">
        @forelse($bookings as $booking)
            @php($refundReview = $booking->paymentTransactions->contains(fn ($transaction) => $transaction->status === 'refund_required'))
            <article class="flex flex-wrap items-center justify-between gap-4 rounded-2xl bg-white p-5 shadow-sm"><div><p class="text-xs font-bold uppercase tracking-widest text-slate-400">{{ $booking->type }} · {{ $booking->reference }}</p><h3 class="mt-1 font-bold">{{ $booking->title }}</h3><p class="mt-1 text-sm text-slate-500">{{ $booking->destination?->name ?? 'Travel experience' }} @if($booking->travel_at)· {{ $booking->travel_at->format('d M Y, H:i') }}@endif @if($booking->pnr)· PNR {{ $booking->pnr }}@endif</p>@if($refundReview)<p class="mt-2 text-sm font-semibold text-rose-700">Your payment was received, but the booking could not be confirmed. A refund review is required; please contact support and do not pay again.</p>@elseif($booking->status === 'pnr_pending')<p class="mt-2 text-sm font-semibold text-amber-800">Payment is confirmed. The travel provider has not yet returned a PNR; ticket fulfilment is pending.</p>@endif</div><div class="flex flex-wrap items-center justify-end gap-3 text-right"><div><p class="font-bold">₹{{ number_format((float)$booking->total_amount,2) }}</p><span class="mt-1 inline-block rounded-full bg-amber-50 px-3 py-1 text-xs font-bold capitalize text-slate-700">{{ $refundReview ? 'refund review' : str_replace('_', ' ', $booking->status) }}</span></div>@if(! $refundReview && $booking->status === 'pending' && (float)$booking->total_amount >= 1 && (float)$wallet->balance >= (float)$booking->total_amount)<form method="post" action="{{ route('payments.wallet') }}">@csrf<input type="hidden" name="booking_id" value="{{ $booking->id }}"><button class="rounded-xl border border-cosmic px-4 py-2 text-sm font-bold text-cosmic">Pay with wallet</button></form>@endif @if(! $refundReview && $razorpayCheckoutEnabled && $booking->status === 'pending' && (float)$booking->total_amount >= 1)<button type="button" data-razorpay-booking="{{ $booking->id }}" class="rounded-xl bg-saffron px-4 py-2 text-sm font-bold text-white">Pay securely</button>@endif @if(! $refundReview && $phonepeCheckoutEnabled && $booking->status === 'pending' && (float)$booking->total_amount >= 1)<button type="button" data-phonepe-booking="{{ $booking->id }}" class="rounded-xl bg-cosmic px-4 py-2 text-sm font-bold text-white">Pay with PhonePe</button>@endif @if(! $refundReview && $cashfreeCheckoutEnabled && $booking->status === 'pending' && (float)$booking->total_amount >= 1)<button type="button" data-cashfree-booking="{{ $booking->id }}" class="rounded-xl bg-emerald px-4 py-2 text-sm font-bold text-white">Pay with Cashfree</button>@endif @if($booking->status === 'confirmed' && in_array($booking->type, ['flight','rail','bus'], true))<a href="{{ route('bookings.ticket', $booking) }}" class="rounded-xl bg-cosmic px-4 py-2 text-sm font-bold text-white">Download E-Ticket</a>@endif @if($booking->status === 'pnr_pending' && ($booking->details['fulfillment_status'] ?? null) === 'waiting_for_credentials')<form method="post" action="{{ route('bookings.retry-ticket', $booking) }}">@csrf<button class="rounded-xl border border-amber-300 px-3 py-2 text-xs font-bold text-amber-800">Retry ticketing</button></form>@endif @if(in_array($booking->status, ['pending', 'confirmed', 'pnr_pending', 'refund_required'], true) && (! $booking->travel_at || $booking->travel_at->isFuture()))<form method="post" action="{{ route('bookings.cancel', $booking) }}" class="flex items-center gap-2">@csrf<select name="refund_to" class="rounded-lg border border-slate-200 px-2 py-2 text-xs"><option value="provider">Refund to original payment</option><option value="wallet">Refund to SabDone Wallet</option></select><button class="rounded-xl border border-red-200 px-3 py-2 text-xs font-bold text-red-700">Cancel</button></form>@endif</div></article>
        @empty
            <div class="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center"><p class="font-bold">Your next journey is waiting</p><p class="mt-2 text-sm text-slate-500">Explore a destination and start planning.</p></div>
        @endforelse
    </div>
    <div class="mt-5">{{ $bookings->links() }}</div>
</section>
@endsection
@if($razorpayCheckoutEnabled)
@push('scripts')
<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<script>
document.querySelectorAll('[data-razorpay-booking]').forEach((button) => {
    button.addEventListener('click', async () => {
        button.disabled = true;
        try {
            const response = await fetch(@json(route('payments.razorpay.order')), {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                },
                body: JSON.stringify({booking_id: Number(button.dataset.razorpayBooking)})
            });
            const order = await response.json();
            if (!response.ok) throw new Error(order.message || 'Could not start secure checkout.');
            const checkout = new Razorpay({
                key: order.key,
                order_id: order.order_id,
                amount: order.amount,
                currency: order.currency,
                name: order.name,
                description: order.description,
                handler: async (result) => {
                    const verified = await fetch(@json(route('payments.razorpay.verify')), {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                        },
                        body: JSON.stringify(result)
                    });
                    const confirmation = await verified.json();
                    if (!verified.ok) throw new Error(confirmation.message || 'Payment is awaiting verification.');
                    if (confirmation.status === 'refund_required') {
                        window.alert('Payment was received, but capacity is no longer available. A refund review is required; please contact support.');
                    }
                    window.location.assign(confirmation.redirect);
                },
                modal: {ondismiss: () => { button.disabled = false; }}
            });
            checkout.on('payment.failed', (event) => {
                window.alert(event.error?.description || 'Payment was not completed. You can retry.');
                button.disabled = false;
            });
            checkout.open();
        } catch (error) {
            window.alert(error.message || 'Checkout could not be started.');
            button.disabled = false;
        }
    });
});
</script>
@endpush
@endif
@if($cashfreeCheckoutEnabled)
@push('scripts')
<script src="https://sdk.cashfree.com/js/v3/cashfree.js"></script>
<script>
document.querySelectorAll('[data-cashfree-booking]').forEach((button) => {
    button.addEventListener('click', async () => {
        button.disabled = true;
        try {
            const response = await fetch(@json(route('payments.cashfree.order')), {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                },
                body: JSON.stringify({booking_id: Number(button.dataset.cashfreeBooking)})
            });
            const order = await response.json();
            if (!response.ok) throw new Error(order.message || 'Could not start Cashfree checkout.');
            if (typeof window.Cashfree !== 'function') throw new Error('Cashfree checkout could not be loaded. Please retry.');
            const cashfree = window.Cashfree({mode: order.environment});
            await cashfree.checkout({paymentSessionId: order.payment_session_id, redirectTarget: '_modal'});
            const verified = await fetch(@json(route('payments.cashfree.verify')), {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                },
                body: JSON.stringify({transaction_id: order.transaction_id})
            });
            const confirmation = await verified.json();
            if (!verified.ok && verified.status !== 202) throw new Error(confirmation.message || 'Payment is awaiting verification.');
            if (confirmation.status === 'pending') {
                window.alert('Payment is still processing. Refresh your journeys shortly to check the status.');
                button.disabled = false;
                return;
            }
            if (confirmation.status === 'failed') {
                window.alert('Cashfree did not confirm the payment. You can retry.');
                button.disabled = false;
                return;
            }
            if (confirmation.status === 'refund_required') {
                window.alert('Payment was received, but capacity is no longer available. A refund review is required; please contact support.');
            }
            window.location.assign(confirmation.redirect);
        } catch (error) {
            window.alert(error.message || 'Cashfree checkout could not be started.');
            button.disabled = false;
        }
    });
});
</script>
@endpush
@endif
@if($phonepeCheckoutEnabled)
@push('scripts')
<script src="https://mercury.phonepe.com/web/bundle/checkout.js"></script>
<script>
document.querySelectorAll('[data-phonepe-booking]').forEach((button) => {
    button.addEventListener('click', async () => {
        button.disabled = true;
        try {
            const response = await fetch(@json(route('payments.phonepe.order')), {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                },
                body: JSON.stringify({booking_id: Number(button.dataset.phonepeBooking)})
            });
            const order = await response.json();
            if (!response.ok) throw new Error(order.message || 'Could not start PhonePe checkout.');
            if (!window.PhonePeCheckout?.transact) throw new Error('PhonePe checkout could not be loaded. Please retry.');
            window.PhonePeCheckout.transact({
                tokenUrl: order.redirect_url,
                type: 'IFRAME',
                callback: async () => {
                    const verified = await fetch(@json(route('payments.phonepe.verify')), {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                        },
                        body: JSON.stringify({transaction_id: order.transaction_id})
                    });
                    const confirmation = await verified.json();
                    if (!verified.ok && verified.status !== 202) throw new Error(confirmation.message || 'Payment is awaiting verification.');
                    if (confirmation.status === 'pending') {
                        window.alert('Payment is still processing. Refresh your journeys shortly to check the status.');
                        button.disabled = false;
                        return;
                    }
                    if (confirmation.status === 'refund_required') {
                        window.alert('Payment was received, but capacity is no longer available. A refund review is required; please contact support.');
                    } else if (confirmation.status === 'failed') {
                        window.alert('PhonePe did not confirm the payment. You can retry.');
                        button.disabled = false;
                        return;
                    }
                    window.location.assign(confirmation.redirect);
                }
            });
        } catch (error) {
            window.alert(error.message || 'PhonePe checkout could not be started.');
            button.disabled = false;
        }
    });
});
</script>
@endpush
@endif
