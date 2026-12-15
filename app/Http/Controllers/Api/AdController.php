<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Ad;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AdController extends Controller
{
    // GET /api/ads/active?placement=preroll|midroll (public). Without a placement it's
    // the pre-roll, as before, so older apps keep working.
    // response()->json(null) would serialize to "{}" (Symfony substitutes an
    // empty ArrayObject), which is truthy in JS — return real null explicitly.
    public function active(Request $request)
    {
        $placement = in_array($request->query('placement'), Ad::PLACEMENTS, true)
            ? $request->query('placement')
            : 'preroll';

        $ad = Ad::where('is_active', true)->where('placement', $placement)->first();

        return $ad
            ? response()->json($ad)
            : response('null', 200)->header('Content-Type', 'application/json');
    }

    // GET /api/admin/ads
    public function index()
    {
        return response()->json(Ad::latest()->get());
    }

    // POST /api/admin/ads
    public function store(Request $request)
    {
        $data = $request->validate([
            'title'     => 'required|string|max:255',
            'video'     => 'required|file|mimes:mp4,mov,webm|max:51200', // 50MB
            'is_active' => 'boolean',
            ...$this->placementRules(),
        ]);

        $data['video'] = $request->file('video')->store('ads', 'public');
        // FormData uploads send booleans as strings ("1"/"true") — normalize before
        // it reaches the DB, since MySQL's boolean column expects a real 0/1.
        $data['is_active'] = filter_var($data['is_active'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $data = $this->normalisePlacement($data, 'preroll');

        $ad = DB::transaction(function () use ($data) {
            // One active ad per placement: a new active mid-roll leaves the pre-roll alone.
            if ($data['is_active']) {
                Ad::where('is_active', true)->where('placement', $data['placement'])->update(['is_active' => false]);
            }

            return Ad::create($data);
        });

        return response()->json($ad, 201);
    }

    // PUT /api/admin/ads/{ad}
    public function update(Request $request, Ad $ad)
    {
        $data = $request->validate([
            'title'     => 'string|max:255',
            'video'     => 'nullable|file|mimes:mp4,mov,webm|max:51200',
            'is_active' => 'boolean',
            ...$this->placementRules(),
        ]);

        if ($request->hasFile('video')) {
            if ($oldVideo = $ad->getRawOriginal('video')) {
                Storage::disk('public')->delete($oldVideo);
            }
            $data['video'] = $request->file('video')->store('ads', 'public');
        }
        if (array_key_exists('is_active', $data)) {
            $data['is_active'] = filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN);
        }

        $data = $this->normalisePlacement($data, $ad->placement, $ad);

        DB::transaction(function () use ($data, $ad) {
            if ($data['is_active'] ?? false) {
                Ad::where('is_active', true)
                    ->where('placement', $data['placement'])
                    ->where('id', '!=', $ad->id)
                    ->update(['is_active' => false]);
            }

            $ad->update($data);
        });

        return response()->json($ad->fresh());
    }

    // DELETE /api/admin/ads/{ad}
    public function destroy(Ad $ad)
    {
        if ($video = $ad->getRawOriginal('video')) {
            Storage::disk('public')->delete($video);
        }

        $ad->delete();

        return response()->json(['message' => 'Ad deleted']);
    }

    private function placementRules(): array
    {
        return [
            'placement'             => 'sometimes|in:preroll,midroll',
            // Breaks between 30 seconds and 3 hours in, repeating at least 2 minutes apart.
            'midroll_after_seconds' => 'nullable|integer|min:30|max:10800',
            'midroll_every_seconds' => 'nullable|integer|min:120|max:10800',
        ];
    }

    // Mid-roll needs a first break time; pre-roll never keeps the mid-roll timings.
    private function normalisePlacement(array $data, string $default, ?Ad $ad = null): array
    {
        $data['placement'] = $data['placement'] ?? $default;

        if ($data['placement'] === 'midroll') {
            $after = array_key_exists('midroll_after_seconds', $data)
                ? $data['midroll_after_seconds']
                : $ad?->midroll_after_seconds;
            if (!$after) {
                throw ValidationException::withMessages([
                    'midroll_after_seconds' => 'Choose when the first mid-roll break plays.',
                ]);
            }
        } else {
            $data['midroll_after_seconds'] = null;
            $data['midroll_every_seconds'] = null;
        }

        return $data;
    }
}
