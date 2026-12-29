<?php

namespace App\Http\Middleware;

use App\Services\SystemSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Puts the farm's name, address and contacts saved under Settings in place of the built-in ones. */
class ApplyFarmIdentity
{
    public function handle(Request $request, Closure $next): Response
    {
        app(SystemSettings::class)->applyIdentity();

        return $next($request);
    }
}
