<?php

namespace App\Http\Middleware;

use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * English or Filipino (Tagalog) for the screens, chosen with the EN | TL switch.
 * The choice is kept in the session and in a cookie (1 year), so it stays after logging out.
 */
class SetLocale
{
    public const LOCALES = ['en', 'fil'];

    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->session()->get('locale', $request->cookie('lm-lang'));
        if (!in_array($locale, self::LOCALES, true)) {
            $locale = config('app.locale', 'en');
        }

        app()->setLocale($locale);
        Carbon::setLocale($locale);   // day and month names: "Lunes, Disyembre 21"

        return $next($request);
    }
}
