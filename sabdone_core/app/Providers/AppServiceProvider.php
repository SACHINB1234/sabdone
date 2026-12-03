<?php

namespace App\Providers;

use App\Models\SeoMeta;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        View::composer('layouts.app', function ($view): void {
            $path = '/'.trim(request()->path(), '/');
            $view->with('seoMeta', SeoMeta::query()->where('path', $path === '/' ? '/' : $path)->first());
        });
    }
}
