<?php

namespace App\Http\Middleware;

use App\Models\LoginActivity;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * 1. Logs out a user whose account the owner switched off (takes effect on their next click).
 * 2. Keeps "last active" up to date (at most once a minute) for the owner's Staff page.
 * 3. Tells PostgreSQL which app user is working, so the inventory_audit trigger
 *    (capstone_extras.sql) records the person, not only the database login.
 */
class EnsureAccountActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && !$user->is_active) {
            LoginActivity::record('blocked', $user, null, 'Logged out: account was switched off');
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/login')->withErrors(['username' => __('Your account was switched off by the owner.')]);
        }

        if ($user && (!$user->last_seen_at || $user->last_seen_at->lt(now()->subMinute()))) {
            $user->forceFill(['last_seen_at' => now()])->saveQuietly();
        }

        if ($user && DB::getDriverName() === 'pgsql') {
            DB::select("SELECT set_config('app.username', ?, false)", [$user->username]);
        }

        return $next($request);
    }
}
