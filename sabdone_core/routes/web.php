<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\ArziController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\BookingDispositionController;
use App\Http\Controllers\DestinationController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\HotelReservationController;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\TravelBookingController;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');
Route::get('/search', SearchController::class)->name('search');
Route::get('/destination/{slug}', [DestinationController::class, 'show'])->name('destination.show');
Route::get('/sitemap.xml', SitemapController::class)->name('sitemap');
Route::get('/login', [LoginController::class, 'showLogin'])->name('login');
Route::get('/signup', [LoginController::class, 'showSignup'])->name('signup');
Route::post('/auth/staff-login', [LoginController::class, 'staffLogin'])->middleware('throttle:6,1')->name('auth.staff');
Route::post('/auth/firebase-verify', [LoginController::class, 'verifyFirebase'])->middleware('throttle:10,1')->name('auth.firebase');
Route::post('/logout', [LoginController::class, 'logout'])->middleware('auth')->name('logout');

Route::middleware('auth')->group(function () {
    Route::get('/account', AccountController::class)->name('account');
    Route::post('/bookings/hotel', [HotelReservationController::class, 'store'])
        ->middleware('throttle:5,1')->name('bookings.hotel');
    Route::post('/bookings/travel', [TravelBookingController::class, 'store'])
        ->middleware('throttle:5,1')->name('bookings.travel');
    Route::post('/bookings/{booking}/retry-ticket', [TravelBookingController::class, 'retry'])
        ->middleware('throttle:3,1')->name('bookings.retry-ticket');
    Route::get('/bookings/{booking}/ticket.pdf', [TravelBookingController::class, 'ticket'])
        ->name('bookings.ticket');
    Route::post('/bookings/darshan', [BookingController::class, 'darshan'])->middleware('throttle:5,1')->name('bookings.darshan');
    Route::post('/bookings/{booking}/cancel', [BookingDispositionController::class, 'cancel'])
        ->middleware('throttle:5,1')->name('bookings.cancel');
    Route::post('/arzi', [ArziController::class, 'store'])->middleware('throttle:5,1')->name('arzi.store');
    Route::post('/payments/razorpay/orders', [PaymentController::class, 'createRazorpayOrder'])
        ->middleware('throttle:8,1')->name('payments.razorpay.order');
    Route::post('/payments/razorpay/verify', [PaymentController::class, 'verifyRazorpayPayment'])
        ->middleware('throttle:12,1')->name('payments.razorpay.verify');
    Route::post('/payments/cashfree/orders', [PaymentController::class, 'createCashfreeOrder'])
        ->middleware('throttle:8,1')->name('payments.cashfree.order');
    Route::post('/payments/cashfree/verify', [PaymentController::class, 'verifyCashfreePayment'])
        ->middleware('throttle:12,1')->name('payments.cashfree.verify');
    Route::post('/payments/phonepe/orders', [PaymentController::class, 'createPhonePeOrder'])
        ->middleware('throttle:8,1')->name('payments.phonepe.order');
    Route::post('/payments/phonepe/verify', [PaymentController::class, 'verifyPhonePePayment'])
        ->middleware('throttle:12,1')->name('payments.phonepe.verify');
    Route::post('/payments/wallet', [PaymentController::class, 'payWithWallet'])
        ->middleware('throttle:8,1')->name('payments.wallet');
});

require __DIR__.'/erp.php';
