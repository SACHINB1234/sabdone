<div x-data="{tab:'customer', busy:false}">
    <p class="text-xs font-extrabold uppercase tracking-[.18em] text-saffron">{{ $signup ? 'Join the journey' : 'Your SabDone account' }}</p>
    <h1 class="mt-2 text-3xl font-black tracking-tight">{{ $signup ? 'Create your account' : 'Good to see you again' }}</h1>
    <p class="mt-3 text-sm leading-6 text-slate-500">Choose a secure phone sign-in or continue with your partner and staff account.</p>
    <div class="mt-7 grid grid-cols-2 rounded-xl bg-slate-100 p-1">
        <button type="button" @click="tab='customer'" :class="tab==='customer'?'bg-white text-cosmic shadow-sm':'text-slate-500'" class="rounded-lg py-3 text-sm font-bold">Customer OTP</button>
        <button type="button" @click="tab='staff'" :class="tab==='staff'?'bg-white text-cosmic shadow-sm':'text-slate-500'" class="rounded-lg py-3 text-sm font-bold">Partner &amp; Staff</button>
    </div>
    <div x-show="tab==='customer'" class="mt-7">
        <div id="firebase-status" role="status" class="mb-4 hidden rounded-xl p-3 text-sm"></div>
        <label class="block text-sm font-bold" for="phone-number">Mobile number</label>
        <input id="phone-number" autocomplete="tel" inputmode="tel" placeholder="+91 98765 43210" class="mt-2 w-full rounded-xl border border-slate-200 px-4 py-3.5 outline-none ring-saffron focus:ring-2">
        <div id="recaptcha-container"></div>
        <button id="send-otp" type="button" class="mt-4 w-full rounded-xl bg-saffron py-3.5 font-bold text-white disabled:opacity-50" :disabled="busy">Send secure OTP</button>
        <div id="otp-entry" class="mt-4 hidden">
            <label class="block text-sm font-bold" for="otp-code">6-digit verification code</label>
            <input id="otp-code" autocomplete="one-time-code" inputmode="numeric" maxlength="6" class="mt-2 w-full rounded-xl border border-slate-200 px-4 py-3.5 tracking-[.35em] outline-none focus:border-saffron">
            <button id="verify-otp" type="button" class="mt-3 w-full rounded-xl bg-cosmic py-3.5 font-bold text-white">Verify &amp; continue</button>
        </div>
        @if($signup)<p class="mt-4 text-xs leading-5 text-slate-500">By continuing, you confirm this is your phone number and agree to our terms and privacy notice.</p>@endif
    </div>
    <form x-show="tab==='staff'" x-cloak method="post" action="{{ route('auth.staff') }}" class="mt-7 grid gap-4">
        @csrf
        <label class="text-sm font-bold">Work email<input type="email" name="email" required autocomplete="username" value="{{ old('email') }}" class="mt-2 w-full rounded-xl border border-slate-200 px-4 py-3.5 font-normal outline-none focus:border-saffron"></label>
        <label class="text-sm font-bold">Password<input type="password" name="password" required autocomplete="current-password" class="mt-2 w-full rounded-xl border border-slate-200 px-4 py-3.5 font-normal outline-none focus:border-saffron"></label>
        <label class="flex items-center gap-2 text-sm text-slate-500"><input type="checkbox" name="remember" value="1"> Keep me signed in</label>
        @if($errors->any())<p class="rounded-xl bg-red-50 p-3 text-sm text-red-700">{{ $errors->first() }}</p>@endif
        <button class="rounded-xl bg-cosmic py-3.5 font-bold text-white">Sign in to your portal</button>
    </form>
    <p class="mt-7 text-sm text-slate-500">{{ $signup ? 'Already have a SabDone account?' : 'New to SabDone?' }} <a href="{{ $signup ? route('login') : route('signup') }}" class="font-bold text-saffron">{{ $signup ? 'Sign in' : 'Create account' }}</a></p>
</div>
@push('scripts')
<script src="https://www.gstatic.com/firebasejs/10.12.2/firebase-app-compat.js"></script>
<script src="https://www.gstatic.com/firebasejs/10.12.2/firebase-auth-compat.js"></script>
<script>
(() => {
    const config = @json(config('services.firebase'));
    const status = document.getElementById('firebase-status');
    const sendButton = document.getElementById('send-otp');
    const otpEntry = document.getElementById('otp-entry');
    const show = (message, error = false) => {
        status.textContent = message;
        status.className = `mb-4 rounded-xl p-3 text-sm ${error ? 'bg-red-50 text-red-700' : 'bg-emerald-50 text-emerald-800'}`;
    };
    if (!config.api_key || !config.auth_domain || !config.project_id || !config.app_id) {
        show('Phone sign-in is being configured. Please use staff login or contact support.', true);
        sendButton.disabled = true;
        return;
    }
    firebase.initializeApp({
        apiKey: config.api_key, authDomain: config.auth_domain, projectId: config.project_id,
        appId: config.app_id, messagingSenderId: config.messaging_sender_id || undefined
    });
    const auth = firebase.auth();
    let confirmation = null;
    let verifier = null;
    sendButton.addEventListener('click', async () => {
        try {
            const phone = document.getElementById('phone-number').value.trim().replace(/\s+/g, '');
            if (!/^\+[1-9]\d{7,14}$/.test(phone)) throw new Error('Enter your number with country code, for example +919876543210.');
            sendButton.disabled = true;
            verifier ??= new firebase.auth.RecaptchaVerifier('recaptcha-container', { size: 'invisible' });
            confirmation = await auth.signInWithPhoneNumber(phone, verifier);
            otpEntry.classList.remove('hidden');
            show('A verification code has been sent to your phone.');
        } catch (error) {
            show(error.message || 'We could not send a code. Please try again shortly.', true);
            if (verifier) { verifier.clear(); verifier = null; }
        } finally { sendButton.disabled = false; }
    });
    document.getElementById('verify-otp').addEventListener('click', async () => {
        try {
            const credential = await confirmation.confirm(document.getElementById('otp-code').value.trim());
            const idToken = await credential.user.getIdToken();
            const response = await fetch(@json(route('auth.firebase')), {
                method: 'POST',
                headers: {'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},
                body: JSON.stringify({id_token:idToken})
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.message || 'Sign-in could not be completed.');
            window.location.assign(result.redirect);
        } catch (error) { show(error.message || 'That code could not be verified.', true); }
    });
})();
</script>
@endpush
