<?php

use App\Http\Controllers\ArziController;
use App\Http\Controllers\BookingDispositionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ErpActionController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ScannerController;
use App\Http\Controllers\SupportController;
use Illuminate\Support\Facades\Route;

$portals = [
    'super-admin' => 'super_admin',
    'admin' => 'admin',
    'cms-panel' => 'cms',
    'seo-panel' => 'seo',
    'qc-panel' => 'qc',
    'bdm-panel' => 'bdm,zonal_officer',
    'hotel-erp' => 'hotel_owner',
    'temple-erp' => 'temple_admin',
    'scanner-portal' => 'gate_scanner',
    'support-desk' => 'support_agent',
];

foreach ($portals as $path => $roles) {
    Route::middleware(['auth', 'role:'.$roles])->get('/'.$path, [DashboardController::class, 'index'])
        ->name('erp.'.str_replace('-', '.', $path));
}

Route::middleware(['auth', 'role:super_admin,cms'])->post('/cms-panel/gateway', [ErpActionController::class, 'activateGateway'])
    ->middleware('throttle:10,1')->name('erp.gateway.activate');
Route::middleware(['auth', 'role:super_admin'])->post('/super-admin/staff', [ErpActionController::class, 'createStaff'])
    ->middleware('throttle:5,1')->name('erp.staff.create');
Route::middleware(['auth', 'role:super_admin,bdm,zonal_officer'])->post('/bdm-panel/hotels', [ErpActionController::class, 'onboardHotel'])
    ->middleware('throttle:10,1')->name('erp.hotel.create');
Route::middleware(['auth', 'role:super_admin,cms'])->post('/cms-panel/blocks', [ErpActionController::class, 'saveCmsBlock'])
    ->middleware('throttle:20,1')->name('erp.cms.save');
Route::middleware(['auth', 'role:super_admin,seo'])->post('/seo-panel/meta', [ErpActionController::class, 'saveSeo'])
    ->middleware('throttle:20,1')->name('erp.seo.save');
Route::middleware(['auth', 'role:super_admin,qc'])->post('/qc-panel/hotels/{hotel}/review', [ErpActionController::class, 'reviewHotel'])
    ->middleware('throttle:20,1')->name('erp.hotel.review');
Route::middleware(['auth', 'role:super_admin,qc'])->get('/qc-panel/hotels/{hotel}/kyc', [ErpActionController::class, 'downloadHotelKyc'])
    ->name('erp.hotel.kyc');
Route::middleware(['auth', 'role:super_admin,hotel_owner'])->post('/hotel-erp/rooms/{room}/inventory', [ErpActionController::class, 'updateRoomInventory'])
    ->middleware('throttle:30,1')->name('erp.hotel.inventory');
Route::middleware(['auth', 'role:super_admin,temple_admin'])->post('/temple-erp/destinations/{destination}/crowd-alert', [ErpActionController::class, 'crowdAlert'])
    ->middleware('throttle:5,1')->name('erp.crowd-alert');
Route::middleware(['auth', 'role:super_admin,temple_admin'])->post('/temple-erp/arzi/{arzi}/advance', [ArziController::class, 'advance'])
    ->middleware('throttle:15,1')->name('erp.arzi.advance');
Route::middleware(['auth', 'role:super_admin,temple_admin'])->post('/temple-erp/slots', [ErpActionController::class, 'saveTempleSlot'])
    ->middleware('throttle:15,1')->name('erp.temple.slot.create');
Route::middleware(['auth', 'role:super_admin,temple_admin'])->post('/temple-erp/ledger', [ErpActionController::class, 'recordTempleExpense'])
    ->middleware('throttle:15,1')->name('erp.temple.ledger.create');
Route::middleware(['auth', 'role:super_admin,gate_scanner'])->get('/scanner-portal/device', [ScannerController::class, 'index'])
    ->name('scanner.device');
Route::middleware(['auth', 'role:super_admin,gate_scanner'])->post('/scanner-portal/scan', [ScannerController::class, 'scan'])
    ->middleware('throttle:30,1')->name('scanner.scan');
Route::middleware(['auth', 'role:super_admin,support_agent'])->post('/support-desk/tickets/{ticket}/reply', [SupportController::class, 'reply'])
    ->middleware('throttle:20,1')->name('support.reply');
Route::middleware(['auth', 'role:super_admin,admin'])->post('/admin/payments/{transaction}/refund', [PaymentController::class, 'refund'])
    ->middleware('throttle:5,1')->name('payments.refund');
Route::middleware(['auth', 'role:super_admin,admin,hotel_owner,temple_admin'])
    ->post('/erp/bookings/{booking}/reject', [BookingDispositionController::class, 'reject'])
    ->middleware('throttle:5,1')->name('erp.booking.reject');
