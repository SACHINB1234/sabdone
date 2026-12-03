@extends('layouts.app')
@section('content')
<div class="mx-auto max-w-7xl px-4 py-8 md:px-8">
    <div class="grid gap-7 lg:grid-cols-[230px_1fr]">
        <aside class="h-fit rounded-2xl bg-cosmic p-5 text-white">
            <p class="text-xs font-bold uppercase tracking-widest text-amber">SabDone ERP</p>
            <p class="mt-2 text-lg font-black">{{ str_replace('_',' ',auth()->user()->role) }}</p>
            <nav class="mt-6 grid gap-1 text-sm">
                @foreach([['/super-admin','Master overview','super_admin'],['/admin','Operations','admin'],['/cms-panel','Content & payments','cms'],['/seo-panel','SEO & growth','seo'],['/qc-panel','Quality review','qc'],['/bdm-panel','Business development','bdm'],['/hotel-erp','Hotel operations','hotel_owner'],['/temple-erp','Temple management','temple_admin'],['/scanner-portal','Gate scanner','gate_scanner'],['/support-desk','Support desk','support_agent']] as [$url,$label,$role])
                    @if(auth()->user()->role === 'super_admin' || auth()->user()->role === $role || ($role === 'bdm' && auth()->user()->role === 'zonal_officer'))
                        <a href="{{ $url }}" class="rounded-lg px-3 py-2 text-white/75 transition hover:bg-white/10 hover:text-white">{{ $label }}</a>
                    @endif
                @endforeach
                @if(in_array(auth()->user()->role,['super_admin','gate_scanner'],true))<a href="{{ route('scanner.device') }}" class="rounded-lg px-3 py-2 text-white/75 hover:bg-white/10">Open scanner device</a>@endif
            </nav>
        </aside>
        <section>@yield('dashboard-content')</section>
    </div>
</div>
@endsection
