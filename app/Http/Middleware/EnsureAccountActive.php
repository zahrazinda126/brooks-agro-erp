<?php

namespace App\Http\Middleware;

use App\Services\SystemSwitches;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/*
 | Signs a person out on their next click once HR disables their login, or the
 | System Administrator switches off their role or department.
 | The sign-in screen already refuses disabled accounts; this covers people
 | who were signed in (or remembered) when the account was switched off.
 */
class EnsureAccountActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        $refusal = $user?->is_active ? app(SystemSwitches::class)->refusal($user) : 'This account has been disabled. Contact HR.';

        if (! $user || ! $refusal) {
            return $next($request);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $message = $refusal;

        return $request->expectsJson()
            ? response()->json(['message' => $message], 401)
            : redirect()->route('login')->withErrors(['username' => $message]);
    }
}
