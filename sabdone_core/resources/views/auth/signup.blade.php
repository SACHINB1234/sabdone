@extends('layouts.app')
@section('title', 'Create your SabDone account')
@section('content')
<section class="mx-auto max-w-4xl px-4 py-10 md:px-8 md:py-16">
    <div class="rounded-[2rem] bg-white p-6 shadow-card sm:p-10 md:p-14">@include('auth._form',['signup'=>true])</div>
</section>
@endsection
