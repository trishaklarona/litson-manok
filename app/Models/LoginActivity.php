<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Access log: who logged in or out, failed attempts, and changes the owner made to accounts. */
class LoginActivity extends Model
{
    /** Event => [label, badge class] for the Staff > Access log tab. */
    public const EVENTS = [
        'login' => ['Logged in', 'bg-success'],
        'logout' => ['Logged out', 'bg-secondary'],
        'failed' => ['Failed log-in', 'bg-warning'],
        'blocked' => ['Blocked', 'bg-danger'],
        'created' => ['Account created', 'bg-info'],
        'updated' => ['Account changed', 'bg-info'],
        'password' => ['Password changed', 'bg-info'],
        'deleted' => ['Account deleted', 'bg-danger'],
        'restored' => ['Account restored', 'bg-info'],
        'cleared' => ['Log cleared', 'bg-secondary'],
    ];

    protected $table = 'login_activity';
    protected $primaryKey = 'activity_id';
    public $timestamps = false;

    protected $fillable = ['user_id', 'username', 'event', 'detail', 'ip', 'device', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /** Writes one log row for the current request. */
    public static function record(string $event, ?User $user, ?string $username = null, ?string $detail = null): void
    {
        $request = request();

        static::create([
            'user_id' => $user?->id,
            'username' => mb_substr($username ?? $user?->username ?? '?', 0, 50),
            'event' => $event,
            'detail' => $detail !== null ? mb_substr($detail, 0, 255) : null,
            'ip' => $request?->ip(),
            'device' => self::device((string) $request?->userAgent()),
            'created_at' => now(),
        ]);
    }

    /** "Mozilla/5.0 (Windows NT 10.0...) Chrome/131" -> "Chrome on Windows" */
    public static function device(string $ua): ?string
    {
        if ($ua === '') {
            return null;
        }
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            str_contains($ua, 'Symfony') => 'Test browser',
            default => 'Browser',
        };
        $os = match (true) {
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone') => 'iPhone',
            str_contains($ua, 'iPad') => 'iPad',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh') => 'Mac',
            str_contains($ua, 'Linux') => 'Linux',
            default => null,
        };

        return $os ? "{$browser} on {$os}" : $browser;
    }
}
