<?php

namespace App\Http\Controllers;

use App\Models\CmsBlock;
use App\Models\Destination;
use Illuminate\View\View;

class HomeController extends Controller
{
    public function __invoke(): View
    {
        return view('home', [
            'destinations' => Destination::query()->where('is_published', true)
                ->orderBy('priority_rank')->take(6)->get(),
            'hero' => CmsBlock::query()->where('key', 'home_hero')->where('is_published', true)->first(),
        ]);
    }
}
