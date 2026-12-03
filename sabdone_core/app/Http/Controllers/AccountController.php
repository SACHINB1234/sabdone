<?php

namespace App\Http\Controllers;

use App\Models\PaymentGateway;
use App\Services\PaymentGatewayManager;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AccountController extends Controller
{
    public function __invoke(Request $request, PaymentGatewayManager $gateways): View
    {
        $user = $request->user();
        $bookings = $user->bookings()->with('destination', 'qrPass', 'paymentTransactions')->latest()->paginate(8);
        $wallet = $user->wallet()->firstOrCreate([]);
        $razorpayCheckoutEnabled = $gateways->configured('razorpay')
            && PaymentGateway::query()->where('provider', 'razorpay')->where('is_active', true)->exists();
        $phonepeCheckoutEnabled = $gateways->configured('phonepe')
            && PaymentGateway::query()->where('provider', 'phonepe')->where('is_active', true)->exists();
        $cashfreeCheckoutEnabled = $gateways->configured('cashfree')
            && PaymentGateway::query()->where('provider', 'cashfree')->where('is_active', true)->exists();

        return view('account.index', compact(
            'user',
            'bookings',
            'wallet',
            'razorpayCheckoutEnabled',
            'phonepeCheckoutEnabled',
            'cashfreeCheckoutEnabled',
        ));
    }
}
