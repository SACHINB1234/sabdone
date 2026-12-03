<?php

namespace App\Http\Controllers;

use App\Models\Destination;
use Illuminate\View\View;

class DestinationController extends Controller
{
    public function show(string $slug): View
    {
        $destination = Destination::query()
            ->where('is_published', true)
            ->with([
                'nearby',
                'slots' => fn ($query) => $query->where('is_active', true)->whereDate('slot_date', '>=', today())->orderBy('slot_date'),
                'hotels' => fn ($query) => $query->where('approval_status', 'approved')->with('rooms'),
            ])
            ->where('slug', $slug)
            ->firstOrFail();

        return view('destination.show', compact('destination'));
    }
}
