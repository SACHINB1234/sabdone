<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#1B1F3B">
    <title>{{ $seoMeta?->title ?: trim($__env->yieldContent('title', 'SabDone — journeys with meaning')) }}</title>
    <meta name="description" content="{{ $seoMeta?->description ?: trim($__env->yieldContent('meta_description', 'Plan travel, stays and spiritual experiences with SabDone.')) }}">
    @if($seoMeta?->keywords)<meta name="keywords" content="{{ $seoMeta->keywords }}">@endif
    @if($seoMeta?->schema_json)<script type="application/ld+json">@json($seoMeta->schema_json)</script>@endif
    <link rel="manifest" href="/manifest.json">
    <link rel="icon" href="/icons/sabdone.svg" type="image/svg+xml">
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = { theme: { extend: { colors: {
            cosmic: '#1B1F3B', saffron: '#FF6B00', amber: '#F59E0B',
            emerald: '#10B981', ivory: '#F8FAFC'
        }, boxShadow: { card: '0 16px 40px rgba(27,31,59,.08)' } } } };
    </script>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
    <style>
        [x-cloak]{display:none!important}
        body{font-family:Inter,ui-sans-serif,system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}
        .hero-wash{background:radial-gradient(ellipse at 82% 18%,rgba(245,158,11,.2),transparent 30%),linear-gradient(135deg,#1B1F3B 0%,#252b50 62%,#323761 100%)}
        .service-icon svg{width:26px;height:26px}
        .safe-bottom{padding-bottom:env(safe-area-inset-bottom)}
        @keyframes softpulse{50%{opacity:.55;transform:scale(.97)}}
        .live-pulse{animation:softpulse 1.8s ease-in-out infinite}
        .sheet-backdrop{background:rgba(13,17,40,.52);backdrop-filter:blur(4px)}
    </style>
    @stack('head')
</head>
<body class="bg-ivory text-cosmic antialiased" x-data="{sheet:false, deferredInstall:null, iosHelp:false}">
<header class="relative z-20 border-b border-white/10 bg-cosmic text-white">
    <div class="mx-auto flex max-w-7xl items-center justify-between px-4 py-4 lg:px-8">
        <a href="{{ route('home') }}" class="flex items-center gap-2.5" aria-label="SabDone home">
            <svg viewBox="0 0 48 48" class="h-10 w-10" fill="none" aria-hidden="true">
                <path d="M24 3.5 42 13.8v20.4L24 44.5 6 34.2V13.8L24 3.5Z" fill="#FF6B00"/>
                <path d="m15 25.2 6.1 6.1L34 18.4" stroke="white" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/>
                <circle cx="24" cy="24" r="21.5" stroke="white" stroke-opacity=".45"/>
            </svg>
            <span class="text-xl font-black tracking-tight">sab<span class="text-amber">done</span></span>
        </a>
        <nav class="hidden items-center gap-7 text-sm font-medium text-white/80 md:flex">
            <a href="{{ route('search', ['type'=>'flight']) }}" class="hover:text-white">Flights</a>
            <a href="{{ route('search', ['type'=>'hotel']) }}" class="hover:text-white">Stays</a>
            <a href="{{ route('search', ['type'=>'vip_darshan']) }}" class="hover:text-white">Spiritual journeys</a>
            <a href="{{ route('search') }}" class="hover:text-white">Explore</a>
        </nav>
        <div class="flex items-center gap-3">
            @auth
                <a href="{{ route('account') }}" class="hidden rounded-full border border-white/20 px-4 py-2 text-sm sm:block">{{ auth()->user()->name }} · ₹{{ number_format((float) (auth()->user()->wallet?->balance ?? 0)) }}</a>
                <form method="post" action="{{ route('logout') }}">@csrf<button class="rounded-full bg-white/10 px-4 py-2 text-sm">Sign out</button></form>
            @else
                <a href="{{ route('login') }}" class="rounded-full bg-saffron px-5 py-2.5 text-sm font-semibold text-white shadow-lg shadow-saffron/20">Sign in</a>
            @endauth
        </div>
    </div>
</header>
<main>@yield('content')</main>
<footer class="mt-20 hidden bg-cosmic text-white md:block">
    <div class="mx-auto grid max-w-7xl gap-10 px-8 py-12 md:grid-cols-4">
        <div><div class="text-xl font-black">sab<span class="text-amber">done</span></div><p class="mt-3 max-w-xs text-sm leading-6 text-white/60">One thoughtful place to bring every journey together.</p></div>
        <div><h3 class="font-bold">Discover</h3><div class="mt-4 grid gap-2 text-sm text-white/65"><a href="{{ route('search',['type'=>'flight']) }}">Flights</a><a href="{{ route('search',['type'=>'hotel']) }}">Stays</a><a href="{{ route('search',['type'=>'vip_darshan']) }}">Darshan</a></div></div>
        <div><h3 class="font-bold">Your account</h3><div class="mt-4 grid gap-2 text-sm text-white/65"><a href="{{ route('account') }}">My journeys</a><a href="{{ route('login') }}">Sign in</a><a href="mailto:support@sabdone.com">Support</a></div></div>
        <div><h3 class="font-bold">Travel better</h3><p class="mt-3 text-sm leading-6 text-white/60">Local experiences, clear planning, and space for the moments that matter.</p></div>
    </div>
    <div class="border-t border-white/10 px-8 py-4 text-center text-xs text-white/40">© {{ date('Y') }} SabDone. Journey well.</div>
</footer>
<nav class="safe-bottom fixed inset-x-0 bottom-0 z-30 grid grid-cols-5 border-t border-slate-200 bg-white/95 px-2 pt-2 shadow-[0_-8px_28px_rgba(27,31,59,.08)] backdrop-blur md:hidden" aria-label="Mobile navigation">
    <a class="flex flex-col items-center gap-1 pb-2 text-[10px] font-semibold text-cosmic" href="{{ route('home') }}"><span>⌂</span>Home</a>
    <a class="flex flex-col items-center gap-1 pb-2 text-[10px] font-semibold text-slate-500" href="{{ route('search',['type'=>'vip_darshan']) }}"><span>✦</span>Spiritual</a>
    <a class="-mt-7 flex flex-col items-center gap-1 text-[10px] font-bold text-saffron" href="{{ route('account') }}"><span class="grid h-14 w-14 place-items-center rounded-full border-4 border-white bg-saffron text-xl text-white shadow-lg">✓</span>My Trips</a>
    <a class="flex flex-col items-center gap-1 pb-2 text-[10px] font-semibold text-slate-500" href="{{ route('account') }}"><span>◉</span>Wallet</a>
    <a class="flex flex-col items-center gap-1 pb-2 text-[10px] font-semibold text-slate-500" href="mailto:support@sabdone.com"><span>♡</span>Support</a>
</nav>
<div x-cloak x-show="sheet" x-transition.opacity class="sheet-backdrop fixed inset-0 z-40 md:hidden" @click="sheet=false"></div>
<section x-cloak x-show="sheet" x-transition:enter="transition ease-out duration-300" x-transition:enter-start="translate-y-full" x-transition:enter-end="translate-y-0" class="fixed inset-x-0 bottom-0 z-50 rounded-t-3xl bg-white p-6 shadow-2xl md:hidden" @click.stop>
    <div class="mx-auto mb-5 h-1 w-12 rounded-full bg-slate-200"></div>
    <div class="flex items-center justify-between"><h2 class="text-lg font-bold">Find your next journey</h2><button @click="sheet=false" aria-label="Close" class="text-2xl text-slate-400">×</button></div>
    <form action="{{ route('search') }}" class="mt-5 grid gap-3">
        <select name="type" class="rounded-xl border border-slate-200 p-3"><option value="flight">Flight</option><option value="train">Train</option><option value="bus">Bus</option><option value="hotel">Hotel</option><option value="vip_darshan">VIP Darshan</option></select>
        <input name="query" placeholder="Where would you like to go?" class="rounded-xl border border-slate-200 p-3">
        <button class="rounded-xl bg-saffron py-3 font-semibold text-white">Explore journeys</button>
    </form>
</section>
<div id="install-banner" class="fixed bottom-24 left-4 right-4 z-40 hidden rounded-2xl bg-cosmic p-4 text-white shadow-xl md:bottom-6 md:left-auto md:right-6 md:max-w-sm">
    <div class="flex items-center justify-between gap-3"><div><p class="font-bold">Install SabDone App</p><p class="text-xs text-white/65">Keep your journeys close, even offline.</p></div>
        <button id="install-action" class="rounded-full bg-saffron px-4 py-2 text-sm font-semibold">Install</button>
        <button id="install-close" aria-label="Dismiss install prompt" class="px-1 text-xl text-white/60">×</button>
    </div>
</div>
<dialog id="ios-install-dialog" class="w-[calc(100%-2rem)] max-w-sm rounded-3xl p-6 shadow-2xl backdrop:bg-cosmic/50">
    <form method="dialog"><button class="float-right text-xl text-slate-400" aria-label="Close">×</button></form>
    <div class="mb-3 text-3xl">📲</div><h2 class="text-xl font-bold">Add SabDone to your Home Screen</h2>
    <p class="mt-3 text-sm leading-6 text-slate-600">In Safari, tap the <strong>Share</strong> button, then choose <strong>Add to Home Screen</strong>.</p>
</dialog>
<script>
    (() => {
        const banner = document.getElementById('install-banner');
        const action = document.getElementById('install-action');
        let installEvent = null;
        const isIos = /iphone|ipad|ipod/i.test(navigator.userAgent) && !window.MSStream;
        const standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone;
        if (!standalone && isIos && !localStorage.getItem('sabdone-install-dismissed')) {
            banner.classList.remove('hidden');
            action.addEventListener('click', () => document.getElementById('ios-install-dialog').showModal());
        }
        window.addEventListener('beforeinstallprompt', event => {
            event.preventDefault();
            installEvent = event;
            if (!localStorage.getItem('sabdone-install-dismissed')) banner.classList.remove('hidden');
        });
        action.addEventListener('click', async () => {
            if (!installEvent) return;
            installEvent.prompt();
            await installEvent.userChoice;
            installEvent = null;
            banner.classList.add('hidden');
        });
        document.getElementById('install-close').addEventListener('click', () => {
            localStorage.setItem('sabdone-install-dismissed', '1');
            banner.classList.add('hidden');
        });
        if ('serviceWorker' in navigator) window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}));
    })();
</script>
@stack('scripts')
</body>
</html>
