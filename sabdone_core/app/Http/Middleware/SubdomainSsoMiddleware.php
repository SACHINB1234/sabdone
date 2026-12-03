<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SubdomainSsoMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $host = strtolower($request->getHost());
        $isSabDoneHost = $host === 'sabdone.com' || str_ends_with($host, '.sabdone.com');

        if (app()->environment('production') && $isSabDoneHost) {
            config(['session.domain' => '.sabdone.com']);
            config(['session.secure' => true]);
        }

        return $next($request);
    }
}
