<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoginController extends Controller
{
    public function showLogin(): View
    {
        return view('auth.login');
    }

    public function showSignup(): View
    {
        return view('auth.signup');
    }

    public function staffLogin(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            throw ValidationException::withMessages(['email' => 'The supplied staff credentials are invalid.']);
        }

        $request->session()->regenerate();
        $user = $request->user();
        if (! $user->is_active || $user->role === 'customer') {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            throw ValidationException::withMessages(['email' => 'This account cannot use staff login.']);
        }

        return redirect()->intended($this->dashboardPath($user->role));
    }

    public function verifyFirebase(Request $request): JsonResponse
    {
        $validated = $request->validate(['id_token' => ['required', 'string', 'max:8192']]);
        $apiKey = config('services.firebase.api_key');
        abort_if(! $apiKey, 503, 'Firebase phone authentication is not configured.');

        $response = Http::acceptJson()
            ->asJson()
            ->timeout(10)
            ->post("https://identitytoolkit.googleapis.com/v1/accounts:lookup?key={$apiKey}", [
                'idToken' => $validated['id_token'],
            ]);

        if (! $response->successful()) {
            return response()->json(['message' => 'Firebase could not verify this sign-in.'], 401);
        }

        $firebaseUser = $response->json('users.0');
        if (! is_array($firebaseUser) || empty($firebaseUser['localId']) || empty($firebaseUser['phoneNumber'])) {
            return response()->json(['message' => 'A verified Firebase phone account is required.'], 422);
        }

        $user = User::query()
            ->where('firebase_uid', $firebaseUser['localId'])
            ->orWhere('phone', $firebaseUser['phoneNumber'])
            ->first();

        if ($user && ($user->role !== 'customer' || ($user->firebase_uid && $user->firebase_uid !== $firebaseUser['localId']))) {
            return response()->json(['message' => 'This phone number is linked to a different account.'], 409);
        }

        if (! $user) {
            $user = User::create([
                'name' => $firebaseUser['phoneNumber'],
                'phone' => $firebaseUser['phoneNumber'],
                'firebase_uid' => $firebaseUser['localId'],
                'phone_verified_at' => now(),
                'role' => 'customer',
                'is_active' => true,
            ]);
        } else {
            abort_unless($user->is_active, 403, 'This account is disabled.');
            $user->forceFill([
                'firebase_uid' => $firebaseUser['localId'],
                'phone_verified_at' => $user->phone_verified_at ?? now(),
            ])->save();
        }

        Auth::login($user);
        $request->session()->regenerate();

        return response()->json(['redirect' => route('account')]);
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }

    private function dashboardPath(string $role): string
    {
        return match ($role) {
            'super_admin' => '/super-admin',
            'admin' => '/admin',
            'cms' => '/cms-panel',
            'seo' => '/seo-panel',
            'qc' => '/qc-panel',
            'bdm', 'zonal_officer' => '/bdm-panel',
            'hotel_owner' => '/hotel-erp',
            'temple_admin' => '/temple-erp',
            'gate_scanner' => '/scanner-portal',
            'support_agent' => '/support-desk',
            default => '/account',
        };
    }
}
