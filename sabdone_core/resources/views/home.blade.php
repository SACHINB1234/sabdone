@extends('layouts.app')
@section('title', 'SabDone — travel, stays & sacred journeys')
@section('content')
<section class="hero-wash text-white">
    <div class="mx-auto max-w-7xl px-4 pb-20 pt-14 md:px-8 md:pb-32 md:pt-24">
        <div class="max-w-3xl">
            <p class="mb-5 inline-flex items-center gap-2 rounded-full border border-white/20 bg-white/10 px-4 py-2 text-xs font-bold uppercase tracking-[.18em] text-amber"><span class="live-pulse h-2 w-2 rounded-full bg-amber"></span> Journeys with meaning</p>
            <h1 class="text-4xl font-black leading-[1.08] tracking-tight sm:text-6xl">{{ $hero?->title ?: 'Every way there.' }}<br><span class="text-amber">One place to begin.</span></h1>
            <p class="mt-6 max-w-xl text-base leading-7 text-white/70 md:text-lg">{{ $hero?->content ?: 'Shape your trip, find a welcoming stay, or plan a sacred visit with the details that make the journey yours.' }}</p>
        </div>
        <div class="mt-9 hidden max-w-5xl rounded-3xl bg-white p-3 text-cosmic shadow-2xl md:block" x-data="{active:'flight'}">
            <div class="flex flex-wrap gap-2 px-2 pt-2">
                @foreach(['flight'=>'Flights','train'=>'Trains','bus'=>'Buses','hotel'=>'Hotels','vip_darshan'=>'VIP Darshan'] as $key=>$label)
                    <button @click="active='{{ $key }}'" :class="active==='{{ $key }}'?'bg-cosmic text-white':'bg-slate-100 text-slate-600'" class="rounded-full px-4 py-2 text-sm font-semibold transition">{{ $label }}</button>
                @endforeach
            </div>
            <form action="{{ route('search') }}" class="grid gap-3 p-2 pt-4 md:grid-cols-[1fr_auto_auto]">
                <input type="hidden" name="type" :value="active">
                <label class="rounded-2xl border border-slate-200 px-4 py-3"><span class="block text-xs font-bold uppercase tracking-wider text-slate-400">Start with a place</span><input name="query" placeholder="Temple, city or hill station" class="mt-1 w-full outline-none"></label>
                <label class="rounded-2xl border border-slate-200 px-4 py-3"><span class="block text-xs font-bold uppercase tracking-wider text-slate-400">When</span><input type="date" class="mt-1 w-full outline-none"></label>
                <button class="rounded-2xl bg-saffron px-8 py-4 font-bold text-white transition hover:bg-orange-600">Explore</button>
            </form>
        </div>
        <button @click="sheet=true" class="mt-8 flex w-full items-center justify-between rounded-2xl bg-white p-4 text-left text-cosmic shadow-xl md:hidden"><span><span class="block text-xs font-semibold uppercase tracking-wide text-slate-400">Where would you like to go?</span><span class="mt-1 block font-semibold">Search journeys</span></span><span class="grid h-11 w-11 place-items-center rounded-full bg-saffron text-xl text-white">⌕</span></button>
        <div class="mt-8 flex flex-wrap gap-2 text-xs font-bold">
            <span class="rounded-full bg-emerald/20 px-3 py-1.5 text-emerald-100">NEW · Meaningful stays</span>
            <span class="rounded-full bg-white/10 px-3 py-1.5 text-white"><span class="live-pulse mr-1 inline-block h-1.5 w-1.5 rounded-full bg-red-400"></span> LIVE YATRA · Khatushyam</span>
        </div>
    </div>
</section>
<section class="mx-auto max-w-7xl px-4 py-12 md:px-8 md:py-16">
    <div class="flex items-end justify-between gap-4"><div><p class="text-xs font-bold uppercase tracking-[.18em] text-saffron">A simpler way to go</p><h2 class="mt-2 text-2xl font-black tracking-tight md:text-3xl">Find your kind of journey</h2></div><a href="{{ route('search') }}" class="hidden text-sm font-bold text-saffron sm:block">Explore all <span aria-hidden="true">→</span></a></div>
    @php($services = [
        ['Flights','flight'],['Trains','train'],['Buses','bus'],['Hotels','hotel'],['Cabs','cab'],['Holiday packages','package'],
        ['VIP Darshan','vip'],['Online live darshan','live'],['Online Arzi','arzi'],['Group Yatra','yatra'],['Live crowd radar','radar'],['Offers','offers'],
    ])
    <div class="mt-7 grid grid-cols-4 gap-3 sm:grid-cols-6 md:gap-4">
        @foreach($services as [$label,$icon])
            <a href="{{ route('search',['type'=>in_array($icon,['vip','live','arzi','yatra','radar'])?'vip_darshan':($icon==='hotel'?'hotel':'flight')]) }}" class="group flex min-h-28 flex-col items-center justify-center gap-3 rounded-2xl border border-slate-100 bg-white p-3 text-center shadow-sm transition hover:-translate-y-1 hover:shadow-card">
                <span class="service-icon grid h-12 w-12 place-items-center rounded-2xl bg-orange-50 text-saffron transition group-hover:bg-saffron group-hover:text-white">@include('partials.service-icon',['icon'=>$icon])</span>
                <span class="text-[11px] font-bold leading-tight text-cosmic sm:text-sm">{{ $label }}</span>
            </a>
        @endforeach
    </div>
</section>
<section class="mx-auto max-w-7xl px-4 pb-16 md:px-8">
    <div class="flex items-end justify-between"><div><p class="text-xs font-bold uppercase tracking-[.18em] text-saffron">A little closer to wonder</p><h2 class="mt-2 text-2xl font-black tracking-tight md:text-3xl">Places worth the journey</h2></div><a href="{{ route('search') }}" class="text-sm font-bold text-saffron">See destinations →</a></div>
    <div class="mt-7 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
        @forelse($destinations as $destination)
            <a href="{{ route('destination.show',$destination->slug) }}" class="group overflow-hidden rounded-3xl bg-white shadow-sm transition hover:-translate-y-1 hover:shadow-card">
                <div class="relative h-56 overflow-hidden bg-slate-200"><img src="{{ $destination->image_url }}" alt="{{ $destination->name }}" loading="lazy" class="h-full w-full object-cover transition duration-500 group-hover:scale-105"><span class="absolute left-4 top-4 rounded-full bg-white/95 px-3 py-1.5 text-[10px] font-extrabold uppercase tracking-wider text-saffron">{{ $destination->badge_text ?: 'Explore' }}</span><span class="absolute bottom-4 right-4 rounded-full bg-cosmic/85 px-3 py-1.5 text-xs font-semibold text-white">{{ ucfirst($destination->current_crowd_level) }} crowd</span></div>
                <div class="p-5"><div class="flex items-center justify-between"><h3 class="text-lg font-extrabold">{{ $destination->name }}</h3><span class="text-xl text-saffron">↗</span></div><p class="mt-2 line-clamp-2 text-sm leading-6 text-slate-500">{{ $destination->biography }}</p><p class="mt-4 text-xs font-bold text-slate-400">{{ strtoupper(str_replace('_',' ',$destination->category)) }} · {{ $destination->nearest_airport_code }}</p></div>
            </a>
        @empty
            <p class="rounded-2xl bg-white p-6 text-slate-500">Destination experiences are being prepared.</p>
        @endforelse
    </div>
</section>
@endsection
