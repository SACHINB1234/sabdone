<?php

namespace App\Http\Controllers;

use App\Models\CmsBlock;
use App\Models\Destination;
use App\Models\Hotel;
use App\Models\HotelRoom;
use App\Models\SeoMeta;
use App\Models\TempleEmployee;
use App\Models\TemplePayrollExpense;
use App\Models\TempleSlot;
use App\Models\User;
use App\Services\CrowdAlertNotificationService;
use App\Services\PaymentGatewayManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ErpActionController extends Controller
{
    public function activateGateway(Request $request, PaymentGatewayManager $gateways): RedirectResponse
    {
        $data = $request->validate(['provider' => ['required', 'in:cashfree,razorpay,phonepe,easebuzz,payu']]);
        $gateways->activate($data['provider']);

        return back()->with('status', 'Active payment gateway updated.');
    }

    public function reviewHotel(Request $request, Hotel $hotel): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'qc_remarks' => ['nullable', 'string', 'max:2000'],
        ]);
        $hotel->update(['approval_status' => $data['decision'], 'qc_remarks' => $data['qc_remarks'] ?? null]);

        return back()->with('status', 'Hotel review saved.');
    }

    public function downloadHotelKyc(Hotel $hotel): StreamedResponse
    {
        abort_unless($hotel->kyc_document_path && Storage::disk('local')->exists($hotel->kyc_document_path), 404);

        return Storage::disk('local')->download($hotel->kyc_document_path, 'hotel-kyc-'.$hotel->id);
    }

    public function updateRoomInventory(Request $request, HotelRoom $room): RedirectResponse
    {
        abort_unless(
            $request->user()->role === 'super_admin'
                || $room->hotel()->where('owner_user_id', $request->user()->id)->exists(),
            403,
        );
        $data = $request->validate([
            'inventory' => ['required', 'integer', 'min:0', 'max:100000'],
            'is_sold_out' => ['sometimes', 'boolean'],
        ]);
        $room->update([
            'inventory' => $data['inventory'],
            'is_sold_out' => $request->boolean('is_sold_out') || (int) $data['inventory'] === 0,
        ]);

        return back()->with('status', 'Room inventory updated.');
    }

    public function saveTempleSlot(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'destination_id' => ['required', 'exists:destinations,id'],
            'type' => ['required', 'in:vip_darshan,vvip_darshan,online_darshan'],
            'label' => ['required', 'string', 'max:160'],
            'slot_date' => ['required', 'date', 'after_or_equal:today'],
            'starts_at' => ['required', 'date_format:H:i'],
            'ends_at' => ['required', 'date_format:H:i', 'after:starts_at'],
            'quota' => ['required', 'integer', 'min:1', 'max:100000'],
            'price' => ['required', 'numeric', 'min:0', 'max:1000000'],
        ]);
        abort_unless(
            $request->user()->role === 'super_admin'
                || (int) $request->user()->parent_entity_id === (int) $data['destination_id'],
            403,
        );
        TempleSlot::create($data + ['is_active' => true]);

        return back()->with('status', 'Darshan slot published.');
    }

    public function recordTempleExpense(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'destination_id' => ['required', 'exists:destinations,id'],
            'temple_employee_id' => ['nullable', 'exists:temple_employees,id'],
            'kind' => ['required', 'in:payroll,expense,donation'],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:100000000'],
            'recorded_on' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:120'],
        ]);
        abort_unless(
            $request->user()->role === 'super_admin'
                || (int) $request->user()->parent_entity_id === (int) $data['destination_id'],
            403,
        );
        if (! empty($data['temple_employee_id'])) {
            abort_unless(
                TempleEmployee::whereKey($data['temple_employee_id'])
                    ->where('destination_id', $data['destination_id'])->exists(),
                422,
            );
        }

        TemplePayrollExpense::create($data + ['recorded_by_user_id' => $request->user()->id]);

        return back()->with('status', 'Temple ledger entry recorded.');
    }

    public function crowdAlert(Request $request, Destination $destination, CrowdAlertNotificationService $alerts): RedirectResponse
    {
        abort_unless(
            $request->user()->role === 'super_admin' || (int) $request->user()->parent_entity_id === $destination->id,
            403,
        );
        $data = $request->validate([
            'level' => ['required', 'in:low,moderate,high,heavy'],
            'message' => ['required', 'string', 'max:500'],
        ]);
        $alerts->broadcast($destination, $data['level'], $data['message'], $request->user());

        return back()->with('status', 'Crowd alert sent to users with active bookings.');
    }

    public function createStaff(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'role' => ['required', 'in:'.implode(',', User::ROLES)],
            'password' => ['required', 'string', 'min:12', 'max:128'],
        ]);
        User::create($data + ['is_active' => true]);

        return back()->with('status', 'Staff account created.');
    }

    public function onboardHotel(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'destination_id' => ['required', 'exists:destinations,id'],
            'address' => ['required', 'string', 'max:1000'],
            'phone' => ['nullable', 'string', 'max:24'],
            'kyc_document' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ]);
        $documentPath = $request->file('kyc_document')?->store('hotel-kyc', 'local');
        Hotel::create([
            'destination_id' => $data['destination_id'],
            'onboarded_by_user_id' => $request->user()->id,
            'name' => $data['name'],
            'slug' => Str::slug($data['name']).'-'.Str::lower(Str::random(5)),
            'address' => $data['address'],
            'phone' => $data['phone'] ?? null,
            'kyc_document_path' => $documentPath,
            'approval_status' => 'pending',
        ]);

        return back()->with('status', 'Hotel submitted for quality review.');
    }

    public function saveCmsBlock(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'key' => ['required', 'alpha_dash', 'max:100'],
            'title' => ['required', 'string', 'max:180'],
            'content' => ['nullable', 'string', 'max:12000'],
            'image_url' => ['nullable', 'url', 'max:2000'],
            'is_published' => ['sometimes', 'boolean'],
        ]);
        CmsBlock::updateOrCreate(['key' => $data['key']], $data + ['is_published' => false]);

        return back()->with('status', 'Content block saved.');
    }

    public function saveSeo(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'path' => ['required', 'string', 'max:255', 'starts_with:/'],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:320'],
            'keywords' => ['nullable', 'string', 'max:2000'],
            'schema_json' => ['nullable', 'json'],
        ]);
        $schema = isset($data['schema_json']) ? json_decode($data['schema_json'], true, 512, JSON_THROW_ON_ERROR) : null;
        SeoMeta::updateOrCreate(['path' => $data['path']], [
            'title' => $data['title'] ?? null,
            'description' => $data['description'] ?? null,
            'keywords' => $data['keywords'] ?? null,
            'schema_json' => $schema,
        ]);

        return back()->with('status', 'SEO metadata saved.');
    }
}
