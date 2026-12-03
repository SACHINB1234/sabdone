@extends('layouts.app')
@section('title', 'Sign in — SabDone')
@section('content')
<section class="mx-auto max-w-6xl px-4 py-10 md:px-8 md:py-16">
    <div class="grid overflow-hidden rounded-[2rem] bg-white shadow-card lg:grid-cols-[.9fr_1.1fr]">
        <div class="hero-wash hidden p-10 text-white lg:flex lg:flex-col lg:justify-between">
            <div><p class="text-sm font-bold uppercase tracking-[.2em] text-amber">Welcome to SabDone</p><h1 class="mt-5 text-4xl font-black leading-tight">Your next journey starts with a little ease.</h1><p class="mt-5 max-w-sm leading-7 text-white/65">One account for travel, stays, spiritual visits, and every good moment along the way.</p></div>
            <div class="rounded-2xl border border-white/15 bg-white/10 p-5"><p class="text-sm leading-6 text-white/75">“The journey is more than the destination. Make room for both.”</p><p class="mt-3 text-xs font-bold uppercase tracking-widest text-amber">The SabDone promise</p></div>
        </div>
        <div class="p-6 sm:p-10 md:p-14">@include('auth._form',['signup'=>false])</div>
    </div>
</section>
@endsection
