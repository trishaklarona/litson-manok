<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // English / Filipino switch (EN | TL)
        $middleware->web(append: [\App\Http\Middleware\SetLocale::class]);
        // The language cookie is a plain "en" or "fil", readable without the app key
        $middleware->encryptCookies(except: ['lm-lang']);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // A page left open too long: instead of "419 Page Expired", go to the login page with a clear message
        $exceptions->render(function (\Illuminate\Session\TokenMismatchException|\Symfony\Component\HttpKernel\Exception\HttpException $e, $request) {
            $is419 = $e instanceof \Illuminate\Session\TokenMismatchException
                || ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpException && $e->getStatusCode() === 419);
            if ($is419 && !$request->expectsJson()) {
                return redirect()->guest('/login')->withErrors([
                    'username' => __('Your session expired because the page was open for a long time. Log in again, then enter the form again.'),
                ]);
            }
        });
    })->create();
