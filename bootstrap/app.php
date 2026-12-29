<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {

        // Hosting (DigitalOcean App Platform / Render) ends HTTPS at its proxy: trust it so
        // the app knows requests are secure and sees each visitor's real address.
        $middleware->trustProxies(at: '*');

        /*
         | Short names for our two guards, so routes can say
         | ->middleware('module:poultry,create') instead of the full
         | class name.
         */
        $middleware->alias([
            'module'           => \App\Http\Middleware\EnsureModuleAccess::class,
            'password.settled' => \App\Http\Middleware\ForcePasswordChange::class,
        ]);

        // Disabled accounts are signed out on their next request; switched-off areas are refused.
        $middleware->web(append: [\App\Http\Middleware\ApplyFarmIdentity::class, \App\Http\Middleware\EnsureAccountActive::class, \App\Http\Middleware\EnsureAreaOpen::class]);

        // Where an already-signed-in person goes if they hit /login.
        $middleware->redirectUsersTo('/dashboard');

        // Where a signed-out person goes if they hit a protected page.
        $middleware->redirectGuestsTo('/login');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        /*
         | A rule refused what was submitted (abort 422): go back to the form with the reason and
         | what was typed, instead of a bare error page. Opened links get resources/views/errors/422.
         */
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() !== 422 || $request->isMethod('GET') || $request->expectsJson() || ! $request->hasSession()) return null;

            return back()
                ->withInput($request->except(['password', 'password_confirmation', 'current_password', 'payload']))
                ->withErrors(['action' => $e->getMessage() ?: 'This could not be done. Reload the page, check the details and try again.']);
        });
    })->create();
