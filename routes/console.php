<?php

use App\Models\LoginActivity;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;

/*
 * If the owner forgets the password, reset it on the computer where the system runs:
 *     php artisan owner:password
 * (only someone with access to that computer and the project folder can do this)
 */
Artisan::command('owner:password {username=owner}', function (string $username) {
    $user = User::where('username', $username)->where('role', 'owner')->first();
    if (!$user) {
        $this->error("No owner account with the username \"{$username}\".");
        $this->line('Owner accounts: ' . (User::where('role', 'owner')->pluck('username')->implode(', ') ?: 'none'));

        return 1;
    }

    $password = $this->secret('New password (at least 8 characters)');
    if (strlen((string) $password) < 8) {
        $this->error('The password must be at least 8 characters. Nothing was changed.');

        return 1;
    }
    if ($password !== $this->secret('Repeat the new password')) {
        $this->error('The two passwords are different. Nothing was changed.');

        return 1;
    }

    $user->forceFill(['password' => $password, 'is_active' => true])->save();
    LoginActivity::create([
        'user_id' => $user->id, 'username' => $user->username, 'event' => 'password',
        'detail' => 'Reset from the server with "php artisan owner:password"', 'created_at' => now(),
    ]);
    $this->info("Password changed for {$user->name} ({$user->username}).");

    return 0;
})->purpose('Reset the owner password if it was forgotten');
