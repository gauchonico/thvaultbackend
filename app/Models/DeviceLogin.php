<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class DeviceLogin extends Model
{
    public const TTL_MINUTES = 10;
    public const POLL_SECONDS = 5;

    protected $fillable = ['device_code_hash', 'user_code', 'device_name', 'status', 'user_id', 'expires_at', 'approved_at'];

    protected $casts = ['expires_at' => 'datetime', 'approved_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    // Easy to read off a TV and type on a phone: no 0/O, 1/I/L, 5/S, 2/Z.
    public static function newUserCode(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRTUVWXY346789';
        do {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $code = substr($code, 0, 4) . '-' . substr($code, 4);
        } while (self::where('user_code', $code)->where('status', 'pending')->where('expires_at', '>', now())->exists());

        return $code;
    }

    // People type codes with or without the dash, in any case, sometimes with spaces.
    public static function normalise(string $code): string
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));

        return strlen($clean) === 8 ? substr($clean, 0, 4) . '-' . substr($clean, 4) : $clean;
    }

    public static function hash(string $deviceCode): string
    {
        return hash('sha256', $deviceCode);
    }

    public static function newDeviceCode(): string
    {
        return Str::random(48);
    }
}
