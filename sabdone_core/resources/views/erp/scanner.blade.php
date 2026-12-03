@extends('layouts.app')
@section('title', 'Gate scanner — SabDone')
@section('content')
<section class="mx-auto max-w-2xl px-4 py-8 md:px-8">
    <a href="{{ url('/scanner-portal') }}" class="text-sm font-bold text-saffron">← Scanner portal</a>
    <div class="mt-5 rounded-3xl bg-cosmic p-5 text-white sm:p-8">
        <p class="text-xs font-bold uppercase tracking-widest text-amber">Entry verification</p><h1 class="mt-2 text-3xl font-black">SabDone Gate</h1>
        <div id="scan-result" class="mt-6 rounded-2xl bg-white/10 p-5 text-center text-lg font-black" role="status">Ready to scan a pass</div>
        <div id="reader" class="mt-5 overflow-hidden rounded-xl bg-white"></div>
        <p class="mt-4 text-xs leading-5 text-white/60">Camera access requires HTTPS. Each pass is atomically marked as used to prevent duplicate entry.</p>
    </div>
</section>
@endsection
@push('scripts')
<script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script>
(() => {
    const output = document.getElementById('scan-result');
    let handling = false;
    const scanner = new Html5Qrcode('reader');
    const render = (text, valid) => {
        output.textContent = text;
        output.className = `mt-6 rounded-2xl p-5 text-center text-lg font-black ${valid?'bg-emerald text-white':'bg-red-600 text-white'}`;
    };
    const onScan = async decodedText => {
        if (handling) return;
        handling = true;
        try {
            const response = await fetch(@json(route('scanner.scan')), {
                method:'POST',
                headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},
                body:JSON.stringify({token:decodedText,device_id:'web-kiosk'})
            });
            const result = await response.json();
            if (result.valid) render(`VALID — ALLOW ENTRY · ${result.booking_reference}`, true);
            else render(result.reason === 'already_scanned' ? 'ALREADY SCANNED — DO NOT ADMIT' : 'INVALID PASS — DO NOT ADMIT', false);
        } catch {
            render('SCAN SERVICE UNAVAILABLE — RETRY', false);
        } finally { window.setTimeout(() => { handling = false; }, 1800); }
    };
    Html5Qrcode.getCameras().then(cameras => {
        if (!cameras.length) throw new Error('No camera available');
        return scanner.start({facingMode:'environment'}, {fps:10,qrbox:{width:250,height:250}}, onScan);
    }).catch(() => render('CAMERA UNAVAILABLE — CHECK HTTPS PERMISSION', false));
})();
</script>
@endpush
