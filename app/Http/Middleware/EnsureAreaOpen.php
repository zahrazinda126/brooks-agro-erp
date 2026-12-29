<?php

namespace App\Http\Middleware;

use App\Services\SystemSwitches;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Refuses pages and changes in an area the System Administrator has switched off. */
class EnsureAreaOpen
{
    public function handle(Request $request, Closure $next): Response
    {
        $area = $request->user() ? app(SystemSwitches::class)->closedArea($request) : null;
        if (! $area) return $next($request);

        $message = "$area is switched off for now. The System Administrator can switch it on again from the dashboard.";

        return $request->expectsJson()
            ? response()->json(['message' => $message], 403)
            : response()->view('errors.message', ['heading' => 'Switched off', 'message' => $message], 403);
    }
}
