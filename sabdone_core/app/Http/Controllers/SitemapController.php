<?php

namespace App\Http\Controllers;

use App\Models\Destination;
use Illuminate\Http\Response;

class SitemapController extends Controller
{
    public function __invoke(): Response
    {
        $urls = Destination::query()->where('is_published', true)->get(['slug', 'updated_at'])
            ->map(fn (Destination $destination) => [
                'loc' => route('destination.show', $destination->slug),
                'lastmod' => $destination->updated_at?->toAtomString(),
            ]);

        return response()->view('sitemap', ['urls' => $urls], 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }
}
