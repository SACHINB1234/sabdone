<?php

namespace App\Http\Controllers;

use App\Models\Destination;
use App\Services\BusApiService;
use App\Services\FlightApiService;
use App\Services\HotelInventoryService;
use App\Services\IrctcRailService;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

class SearchController extends Controller
{
    public function __invoke(
        Request $request,
        HotelInventoryService $hotelInventory,
        FlightApiService $flights,
        IrctcRailService $rail,
        BusApiService $bus,
    ): View {
        $filters = $request->validate([
            'type' => ['nullable', 'in:flight,train,bus,hotel,vip_darshan'],
            'query' => ['nullable', 'string', 'max:120'],
            'guests' => ['nullable', 'integer', 'min:1', 'max:16'],
            'check_in' => ['nullable', 'required_with:check_out', 'date_format:Y-m-d', 'after_or_equal:today'],
            'check_out' => ['nullable', 'required_with:check_in', 'date_format:Y-m-d', 'after:check_in'],
            'originLocationCode' => ['nullable', 'alpha', 'size:3', 'required_if:type,flight'],
            'destinationLocationCode' => ['nullable', 'alpha', 'size:3', 'different:originLocationCode', 'required_if:type,flight'],
            'departureDate' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today', 'required_if:type,flight'],
            'adults' => ['nullable', 'integer', 'min:1', 'max:9'],
            'source' => ['nullable', 'string', 'max:20', 'required_if:type,train'],
            'destination' => ['nullable', 'string', 'max:20', 'different:source', 'required_if:type,train'],
            'journeyDate' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today', 'required_if:type,train'],
            'quota' => ['nullable', 'string', 'max:20'],
            'origin_id' => ['nullable', 'string', 'max:80', 'required_if:type,bus'],
            'destination_id' => ['nullable', 'string', 'max:80', 'different:origin_id', 'required_if:type,bus'],
            'travel_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today', 'required_if:type,bus'],
            'schedule_id' => ['nullable', 'string', 'max:80'],
        ]);
        $type = $filters['type'] ?? 'vip_darshan';
        if ($type === 'hotel') {
            return view('search', [
                'results' => $hotelInventory->search(
                    $filters['query'] ?? null,
                    (int) ($filters['guests'] ?? 1),
                    $filters['check_in'] ?? null,
                    $filters['check_out'] ?? null,
                ),
                'type' => $type,
                'providerNotice' => false,
                'providerResults' => null,
                'guests' => (int) ($filters['guests'] ?? 1),
                'checkIn' => $filters['check_in'] ?? null,
                'checkOut' => $filters['check_out'] ?? null,
            ]);
        }

        if (in_array($type, ['flight', 'train', 'bus'], true)) {
            $providerResults = null;
            $providerNotice = null;
            try {
                $providerResults = match ($type) {
                    'flight' => $flights->search([
                        'originLocationCode' => $filters['originLocationCode'],
                        'destinationLocationCode' => $filters['destinationLocationCode'],
                        'departureDate' => $filters['departureDate'],
                        'adults' => (int) ($filters['adults'] ?? 1),
                        'currencyCode' => 'INR',
                    ]),
                    'train' => $rail->search([
                        'source' => $filters['source'],
                        'destination' => $filters['destination'],
                        'journeyDate' => $filters['journeyDate'],
                        'quota' => $filters['quota'] ?? 'GN',
                    ]),
                    'bus' => isset($filters['schedule_id'])
                        ? $bus->schedule($filters['schedule_id'])
                        : $bus->schedules($filters['origin_id'], $filters['destination_id'], $filters['travel_date']),
                };
            } catch (RuntimeException $exception) {
                $providerNotice = $exception->getMessage();
            }

            return view('search', [
                'results' => collect(),
                'type' => $type,
                'providerNotice' => $providerNotice,
                'providerResults' => $providerResults,
                'guests' => (int) ($filters['guests'] ?? 1),
                'checkIn' => $filters['check_in'] ?? null,
                'checkOut' => $filters['check_out'] ?? null,
            ]);
        }

        $results = Destination::query()->where('is_published', true)
            ->when($filters['query'] ?? null, fn ($query, $term) => $query->where('name', 'like', "%{$term}%"))
            ->orderBy('priority_rank')->take(12)->get();

        return view('search', [
            'results' => $results,
            'type' => $type,
            'providerNotice' => in_array($type, ['flight', 'train', 'bus'], true),
            'providerResults' => null,
            'guests' => (int) ($filters['guests'] ?? 1),
            'checkIn' => $filters['check_in'] ?? null,
            'checkOut' => $filters['check_out'] ?? null,
        ]);
    }
}
