<?php

namespace App\Http\Controllers;

use App\Models\ArziRequest;
use App\Models\Booking;
use App\Models\Destination;
use App\Models\Hotel;
use App\Models\HotelRoom;
use App\Models\PaymentGateway;
use App\Models\QrPass;
use App\Models\SupportTicket;
use App\Models\TempleEmployee;
use App\Models\TemplePayrollExpense;
use App\Models\TempleSlot;
use App\Models\User;
use App\Services\PaymentGatewayManager;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(PaymentGatewayManager $gatewayManager): View
    {
        $user = request()->user();
        $role = $user->role;
        $globalAccess = in_array($role, ['super_admin', 'admin'], true);
        $templeScope = $role === 'temple_admin' ? $user->parent_entity_id : null;
        $stats = $globalAccess
            ? [
                ['label' => 'Customers & staff', 'value' => User::count()],
                ['label' => 'Bookings', 'value' => Booking::count()],
                ['label' => 'Published destinations', 'value' => Destination::where('is_published', true)->count()],
                ['label' => 'Open support', 'value' => SupportTicket::where('status', 'open')->count()],
            ]
            : [
                ['label' => 'Your portal', 'value' => 1],
                ['label' => 'Pending work', 'value' => match ($role) {
                    'qc' => Hotel::where('approval_status', 'pending')->count(),
                    'bdm', 'zonal_officer' => Hotel::where('onboarded_by_user_id', $user->id)->count(),
                    'hotel_owner' => HotelRoom::whereHas('hotel', fn ($query) => $query->where('owner_user_id', $user->id))->count(),
                    'temple_admin' => ArziRequest::where('destination_id', $templeScope)->where('status', '!=', 'delivered')->count(),
                    'support_agent' => SupportTicket::where(fn ($query) => $query
                        ->whereNull('assigned_to_user_id')
                        ->orWhere('assigned_to_user_id', $user->id))
                        ->whereIn('status', ['open', 'in_progress'])
                        ->count(),
                    'gate_scanner' => QrPass::where('scanned_by_user_id', $user->id)->count(),
                    default => 0,
                }],
                ['label' => 'Published destinations', 'value' => Destination::where('is_published', true)->count()],
                ['label' => 'Account role', 'value' => 1],
            ];

        $gateways = in_array($role, ['super_admin', 'cms'], true)
            ? PaymentGateway::orderBy('provider')->get()
            : PaymentGateway::query()->whereRaw('1 = 0')->get();
        $gateways->each(fn ($gateway) => $gateway->setAttribute(
            'is_configured',
            $gatewayManager->configured($gateway->provider),
        ));

        return view('erp.dashboard', [
            'stats' => $stats,
            'recentBookings' => $globalAccess ? Booking::with('user', 'destination')->latest()->take(8)->get() : collect(),
            'rejectableBookings' => Booking::query()
                ->with('user', 'destination')
                ->whereIn('status', ['pending', 'confirmed', 'pnr_pending', 'refund_required'])
                ->where(function ($query) use ($role, $user, $globalAccess): void {
                    if ($role === 'hotel_owner') {
                        $query->where('type', 'hotel')
                            ->whereHas('hotelReservation.room.hotel', fn ($hotel) => $hotel->where('owner_user_id', $user->id));
                    } elseif ($role === 'temple_admin') {
                        $query->whereIn('type', ['vip_darshan', 'vvip_darshan', 'online_darshan'])
                            ->whereHas('destination', fn ($destination) => $destination->whereKey($user->parent_entity_id ?? 0));
                    } elseif ($globalAccess) {
                        $query->whereIn('type', ['hotel', 'flight', 'rail', 'bus', 'vip_darshan', 'vvip_darshan', 'online_darshan']);
                    } else {
                        $query->whereRaw('1 = 0');
                    }
                })
                ->latest()->take(20)->get(),
            'pendingHotels' => in_array($role, ['super_admin', 'qc'], true)
                ? Hotel::where('approval_status', 'pending')->with('destination')->take(8)->get()
                : collect(),
            'gateways' => $gateways,
            'staff' => $role === 'super_admin' ? User::orderBy('role')->take(25)->get() : collect(),
            'destinations' => in_array($role, ['super_admin', 'bdm', 'zonal_officer', 'temple_admin'], true)
                ? Destination::when($role === 'temple_admin', fn ($query) => $query->whereKey($templeScope ?? 0))
                    ->orderBy('name')->get()
                : collect(),
            'rooms' => $role === 'hotel_owner'
                ? HotelRoom::with('hotel')->whereHas('hotel', fn ($query) => $query->where('owner_user_id', $user->id))->latest()->take(12)->get()
                : collect(),
            'slots' => in_array($role, ['super_admin', 'temple_admin'], true)
                ? TempleSlot::with('destination')->where('is_active', true)
                    ->when($role === 'temple_admin', fn ($query) => $query->where('destination_id', $templeScope ?? 0))
                    ->orderBy('slot_date')->take(10)->get()
                : collect(),
            'employees' => in_array($role, ['super_admin', 'temple_admin'], true)
                ? TempleEmployee::when($role === 'temple_admin', fn ($query) => $query->where('destination_id', $templeScope ?? 0))
                    ->orderBy('name')->get()
                : collect(),
            'ledgerEntries' => in_array($role, ['super_admin', 'temple_admin'], true)
                ? TemplePayrollExpense::with('destination', 'employee')
                    ->when($role === 'temple_admin', fn ($query) => $query->where('destination_id', $templeScope ?? 0))
                    ->latest('recorded_on')->take(12)->get()
                : collect(),
            'tickets' => in_array($role, ['super_admin', 'support_agent'], true)
                ? SupportTicket::with(['user', 'messages.user'])
                    ->when($role === 'support_agent', fn ($query) => $query
                        ->where(fn ($query) => $query->whereNull('assigned_to_user_id')->orWhere('assigned_to_user_id', $user->id)))
                    ->whereIn('status', ['open', 'in_progress'])->latest()->take(10)->get()
                : collect(),
            'arziRequests' => in_array($role, ['super_admin', 'temple_admin'], true)
                ? ArziRequest::with(['destination', 'user'])
                    ->when($role === 'temple_admin', fn ($query) => $query->where('destination_id', $templeScope ?? 0))
                    ->latest()->take(10)->get()
                : collect(),
        ]);
    }
}
