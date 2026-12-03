@extends('layouts.app')
@section('title', 'Explore journeys — SabDone')
@section('content')
<section class="mx-auto max-w-7xl px-4 py-10 md:px-8 md:py-14">
    <p class="text-xs font-bold uppercase tracking-[.18em] text-saffron">SabDone explore</p><h1 class="mt-2 text-3xl font-black">Find a journey that fits</h1>
    <form class="mt-6 grid gap-3 rounded-3xl bg-white p-4 shadow-card sm:grid-cols-2 lg:grid-cols-4">
        <select name="type" class="rounded-xl border border-slate-200 p-3">@foreach(['flight'=>'Flights','train'=>'Trains','bus'=>'Buses','hotel'=>'Hotels','vip_darshan'=>'VIP Darshan'] as $key=>$label)<option value="{{ $key }}" @selected($type===$key)>{{ $label }}</option>@endforeach</select>
        <input name="query" value="{{ request('query') }}" placeholder="Destination or experience" class="rounded-xl border border-slate-200 p-3">
        @if($type === 'flight')
            <input name="originLocationCode" value="{{ request('originLocationCode') }}" required maxlength="3" placeholder="Origin IATA (e.g. PNQ)" class="rounded-xl border border-slate-200 p-3">
            <input name="destinationLocationCode" value="{{ request('destinationLocationCode') }}" required maxlength="3" placeholder="Destination IATA" class="rounded-xl border border-slate-200 p-3">
            <input type="date" name="departureDate" value="{{ request('departureDate') }}" min="{{ today()->toDateString() }}" required class="rounded-xl border border-slate-200 p-3">
            <input type="number" name="adults" min="1" max="9" value="{{ request('adults', 1) }}" aria-label="Adults" class="rounded-xl border border-slate-200 p-3">
        @elseif($type === 'train')
            <input name="source" value="{{ request('source') }}" required placeholder="Origin station code" class="rounded-xl border border-slate-200 p-3">
            <input name="destination" value="{{ request('destination') }}" required placeholder="Destination station code" class="rounded-xl border border-slate-200 p-3">
            <input type="date" name="journeyDate" value="{{ request('journeyDate') }}" min="{{ today()->toDateString() }}" required class="rounded-xl border border-slate-200 p-3">
            <input name="quota" value="{{ request('quota', 'GN') }}" maxlength="20" placeholder="Quota (e.g. GN)" class="rounded-xl border border-slate-200 p-3">
        @elseif($type === 'bus')
            <input name="origin_id" value="{{ request('origin_id') }}" required placeholder="Bus origin ID" class="rounded-xl border border-slate-200 p-3">
            <input name="destination_id" value="{{ request('destination_id') }}" required placeholder="Bus destination ID" class="rounded-xl border border-slate-200 p-3">
            <input type="date" name="travel_date" value="{{ request('travel_date') }}" min="{{ today()->toDateString() }}" required class="rounded-xl border border-slate-200 p-3">
        @elseif($type === 'hotel')
            <input type="number" name="guests" min="1" max="16" value="{{ $guests }}" aria-label="Guests" class="rounded-xl border border-slate-200 p-3">
            <input type="date" name="check_in" value="{{ $checkIn }}" min="{{ today()->toDateString() }}" aria-label="Check-in date" class="rounded-xl border border-slate-200 p-3">
            <input type="date" name="check_out" value="{{ $checkOut }}" min="{{ today()->addDay()->toDateString() }}" aria-label="Check-out date" class="rounded-xl border border-slate-200 p-3">
        @endif
        <button class="rounded-xl bg-saffron px-7 py-3 font-bold text-white">Search</button>
    </form>
    @if($providerNotice)<p class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">{{ is_string($providerNotice) ? $providerNotice : "Live supplier search for {$type} is not enabled." }}</p>@endif
    @if(in_array($type, ['flight','train','bus'], true))
        @include('search.travel-results')
    @else
    <div class="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        @if($type === 'hotel')
            @forelse($results as $hotel)
                <article class="overflow-hidden rounded-2xl bg-white shadow-sm">
                    @if($hotel->image_url)<img src="{{ $hotel->image_url }}" alt="{{ $hotel->name }}" class="h-44 w-full object-cover">@endif
                    <div class="p-4">
                        <h2 class="font-bold">{{ $hotel->name }}</h2>
                        <p class="mt-1 text-sm text-slate-500">{{ $hotel->destination?->name }} · {{ $hotel->address }}</p>
                        <p class="mt-2 text-xs text-emerald">Approved property · inventory recorded in SabDone</p>
                        <div class="mt-4 grid gap-2">
                            @foreach($hotel->rooms as $room)
                                <div class="flex items-center justify-between gap-3 rounded-xl bg-slate-50 p-3">
                                    <div><p class="text-sm font-bold">{{ $room->name }}</p><p class="text-xs text-slate-500">Up to {{ $room->capacity }} guests · @if($checkIn && $checkOut){{ max(0, $room->total_rooms - (int)($room->reserved_rooms ?? 0)) }} rooms available for dates @else{{ $room->total_rooms }} total rooms @endif</p></div>
                                    <p class="shrink-0 text-sm font-black">₹{{ number_format((float) $room->price_per_night, 2) }}<span class="block text-right text-xs font-normal text-slate-500">per night</span></p>
                                </div>
                                @if($checkIn && $checkOut)
                                    <form method="post" action="{{ route('bookings.hotel') }}" class="flex flex-wrap items-center gap-2 rounded-xl border border-slate-100 p-3">
                                        @csrf
                                        <input type="hidden" name="room_id" value="{{ $room->id }}">
                                        <input type="hidden" name="check_in" value="{{ $checkIn }}">
                                        <input type="hidden" name="check_out" value="{{ $checkOut }}">
                                        <input type="hidden" name="guests" value="{{ $guests }}">
                                        <label class="text-xs text-slate-600">Rooms <input type="number" name="quantity" value="1" min="1" max="{{ max(1, $room->total_rooms - (int)($room->reserved_rooms ?? 0)) }}" class="ml-1 w-16 rounded border p-1"></label>
                                        <button class="ml-auto rounded-lg bg-cosmic px-3 py-2 text-xs font-bold text-white">Hold &amp; continue to payment</button>
                                    </form>
                                @endif
                            @endforeach
                        </div>
                    </div>
                </article>
            @empty<p class="rounded-2xl bg-white p-6 text-sm text-slate-500">No approved properties match this destination and guest count.</p>@endforelse
        @else
            @forelse($results as $destination)<a href="{{ route('destination.show',$destination->slug) }}" class="overflow-hidden rounded-2xl bg-white shadow-sm transition hover:shadow-card"><img src="{{ $destination->image_url }}" alt="{{ $destination->name }}" class="h-44 w-full object-cover"><div class="p-4"><div class="flex justify-between"><h2 class="font-bold">{{ $destination->name }}</h2><span class="text-xs font-bold text-emerald">{{ ucfirst($destination->current_crowd_level) }}</span></div><p class="mt-2 line-clamp-2 text-sm text-slate-500">{{ $destination->biography }}</p></div></a>
            @empty<p class="rounded-2xl bg-white p-6 text-sm text-slate-500">No destination matches that search.</p>@endforelse
        @endif
    </div>
    @if($type === 'hotel')<p class="mt-5 text-xs text-slate-500">Choose dates to see room availability after overlapping active reservations. Holds expire after 20 minutes unless paid; the room owner controls total room inventory.</p>@endif
    @endif
</section>
@endsection
