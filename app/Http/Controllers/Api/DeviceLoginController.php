<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeviceLogin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * "Sign in with your phone" for TVs (like YouTube or Netflix on a TV):
 *  1. the TV asks for a code and shows it with a QR code;
 *  2. someone signed in on their phone or computer opens the link and approves it;
 *  3. the TV, polling every few seconds, collects its own token once.
 */
class DeviceLoginController extends Controller
{
    // POST /api/device-login (public) — the TV starts a sign-in
    public function start(Request $request)
    {
        $data = $request->validate(['device_name' => 'nullable|string|max:80']);

        $deviceCode = DeviceLogin::newDeviceCode();
        $login = DeviceLogin::create([
            'device_code_hash' => DeviceLogin::hash($deviceCode),
            'user_code'        => DeviceLogin::newUserCode(),
            'device_name'      => $data['device_name'] ?? null,
            'expires_at'       => now()->addMinutes(DeviceLogin::TTL_MINUTES),
        ]);

        $base = rtrim((string) config('app.frontend_url'), '/');

        return response()->json([
            'device_code'               => $deviceCode,           // secret: only the TV keeps it
            'user_code'                 => $login->user_code,     // shown on screen
            'verification_url'          => $base ? "$base/tv" : null,
            'verification_url_complete' => $base ? "$base/tv?code={$login->user_code}" : null, // for the QR code
            'expires_in'                => DeviceLogin::TTL_MINUTES * 60,
            'interval'                  => DeviceLogin::POLL_SECONDS,
        ], 201);
    }

    // POST /api/device-login/poll (public) — the TV checks whether it was approved
    public function poll(Request $request)
    {
        $data = $request->validate(['device_code' => 'required|string|max:100']);

        $login = DeviceLogin::where('device_code_hash', DeviceLogin::hash($data['device_code']))->first();
        if (!$login) {
            return response()->json(['status' => 'invalid', 'message' => 'Start again to get a new code.'], 404);
        }

        return DB::transaction(function () use ($login) {
            $login = DeviceLogin::whereKey($login->id)->lockForUpdate()->first();

            if ($login->status === 'denied') {
                return response()->json(['status' => 'denied', 'message' => 'Sign-in was cancelled on the phone.'], 403);
            }
            if ($login->status === 'used') {
                return response()->json(['status' => 'used', 'message' => 'This code was already used. Start again.'], 410);
            }
            if ($login->status === 'pending') {
                return $login->isExpired()
                    ? response()->json(['status' => 'expired', 'message' => 'The code expired. Start again for a new one.'], 410)
                    : response()->json(['status' => 'pending', 'interval' => DeviceLogin::POLL_SECONDS], 202);
            }

            // Approved: hand over a token, once. The TV gets its own token and only
            // replaces an older TV token, so the phone that approved stays signed in.
            $user = $login->user;
            $user->tokens()->where('name', 'tv')->delete();
            $token = $user->createToken('tv')->plainTextToken;
            $login->update(['status' => 'used']);

            return response()->json(['status' => 'approved', 'user' => $user, 'token' => $token]);
        });
    }

    // GET /api/device-login/{code} — what the approval page shows
    public function show(string $code)
    {
        $login = $this->pending($code);

        return response()->json([
            'user_code'   => $login->user_code,
            'device_name' => $login->device_name,
            'expires_at'  => $login->expires_at,
        ]);
    }

    // POST /api/device-login/{code}/approve
    public function approve(Request $request, string $code)
    {
        $login = $this->pending($code);
        $login->update(['status' => 'approved', 'user_id' => $request->user()->id, 'approved_at' => now()]);

        return response()->json(['message' => 'Your TV is signed in.', 'device_name' => $login->device_name]);
    }

    // POST /api/device-login/{code}/deny — "That's not my TV"
    public function deny(string $code)
    {
        $this->pending($code)->update(['status' => 'denied']);

        return response()->json(['message' => 'Sign-in cancelled.']);
    }

    private function pending(string $code): DeviceLogin
    {
        $login = DeviceLogin::where('user_code', DeviceLogin::normalise($code))
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        abort_unless($login, 404, 'That code has expired or was already used. Check the code on your TV.');

        return $login;
    }
}
