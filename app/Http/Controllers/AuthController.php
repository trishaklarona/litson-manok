<?php

namespace App\Http\Controllers;

use App\Models\LoginActivity;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Log in / log out and change your own password.
 * There is no public sign-up: only the owner creates staff accounts (StaffController).
 */
class AuthController extends Controller
{
    public function showLogin()
    {
        return view('login');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'username' => 'required|string|max:50',
            'password' => 'required|string',
        ]);

        // Only wrong passwords count: 5 per username per device per minute, then wait.
        $key = 'login:' . Str::lower($credentials['username']) . '|' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $seconds = RateLimiter::availableIn($key);
            $known = User::withTrashed()->where('username', $credentials['username'])->first();
            LoginActivity::record('blocked', $known, $credentials['username'], 'Too many wrong passwords; must wait ' . $seconds . ' seconds');

            return back()->withErrors(['username' => __('Too many wrong passwords. Wait :seconds seconds, then try again.', ['seconds' => $seconds])])
                ->onlyInput('username');
        }

        // Switched-off and deleted accounts cannot log in
        if (Auth::attempt($credentials + ['is_active' => true])) {
            RateLimiter::clear($key);
            $request->session()->regenerate();

            $user = Auth::user();
            $user->forceFill(['last_login_at' => now(), 'last_seen_at' => now()])->save();
            LoginActivity::record('login', $user);
            $home = (!$user->isOwner() && $user->branch_id) ? "/branch/{$user->branch_id}" : '/';

            return redirect()->intended($home);
        }

        RateLimiter::hit($key, 60);

        // Access log: tell apart a wrong password from a correct one on a switched-off or deleted account
        $known = User::withTrashed()->where('username', $credentials['username'])->first();
        if ($known && Hash::check($credentials['password'], $known->password)) {
            LoginActivity::record('blocked', $known, null, $known->trashed() ? 'Account is deleted' : 'Account is switched off');
        } else {
            LoginActivity::record('failed', $known, $credentials['username'], $known ? 'Wrong password' : 'No account with this username');
        }

        return back()
            ->withErrors(['username' => __('Invalid username or password, or the account was switched off by the owner.')])
            ->onlyInput('username');
    }

    public function logout(Request $request)
    {
        if ($request->user()) {
            LoginActivity::record('logout', $request->user());
        }
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }

    public function showPassword()
    {
        return view('account.password');
    }

    public function updatePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:8|max:100|confirmed|different:current_password',
        ]);

        $user = $request->user();
        if (!Hash::check($data['current_password'], $user->password)) {
            return back()->withErrors(['current_password' => __('Your current password is not correct.')]);
        }

        $user->update(['password' => $data['password']]); // hashed by the User model cast
        LoginActivity::record('password', $user, null, 'Changed their own password');
        $request->session()->regenerate();

        return redirect('/account/password')->with('success', __('Password changed.'));
    }
}
