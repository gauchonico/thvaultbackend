<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Show;
use App\Models\Episode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AdminController extends Controller
{
    // GET /api/admin/users
    public function users()
    {
        return response()->json(
            User::orderByDesc('is_admin')->orderByRaw('staff_role is null')->orderByDesc('created_at')
                ->get(['id', 'name', 'email', 'is_admin', 'staff_role', 'created_at'])
        );
    }

    // PUT /api/admin/users/{user}/role { role: admin | editor | finance | null }
    public function updateRole(Request $request, User $user)
    {
        $role = $request->validate(['role' => ['nullable', \Illuminate\Validation\Rule::in(['admin', ...User::STAFF_ROLES])]])['role'] ?? null;

        if ($user->is($request->user())) {
            return response()->json(['message' => "You can't change your own role. Ask another admin."], 422);
        }
        if ($user->is_admin && $role !== 'admin' && User::where('is_admin', true)->count() <= 1) {
            return response()->json(['message' => 'There must always be at least one admin.'], 422);
        }

        $user->forceFill(['is_admin' => $role === 'admin', 'staff_role' => in_array($role, User::STAFF_ROLES, true) ? $role : null])->save();
        // Signing them out everywhere makes the new access apply at once.
        $user->tokens()->delete();
        \Illuminate\Support\Facades\Log::info('Staff role changed', ['by' => $request->user()->id, 'user' => $user->id, 'role' => $role]);

        return response()->json($user->only(['id', 'name', 'email', 'is_admin', 'staff_role', 'created_at', 'staff_areas']));
    }

    // POST /api/admin/episodes/{showId}
    public function addEpisode(Request $request, $showId)
    {
        $data = $request->validate([
            'title'          => 'required|string',
            'season'         => 'required|integer',
            'episode_number' => 'required|integer',
            'duration'       => 'required|string',
            'thumbnail'      => $this->thumbnailRule($request),
            'description'    => 'nullable|string',
            'video_url'      => 'nullable|string',
            'released_at'    => 'nullable|date',
            'aired_at'       => 'nullable|date',
        ]);

        if ($request->hasFile('thumbnail')) {
            $data['thumbnail'] = $request->file('thumbnail')->store('thumbnails', 'public');
        }

        $ep = Episode::create(['show_id' => $showId, ...$data]);
        return response()->json($ep, 201);
    }

    // PUT /api/admin/episodes/{id}
    // Also reachable as POST + _method=PUT so a thumbnail file can be sent as multipart.
    public function updateEpisode(Request $request, Episode $episode)
    {
        $data = $request->validate([
            'title'          => 'string',
            'season'         => 'integer',
            'episode_number' => 'integer',
            'duration'       => 'string',
            'thumbnail'      => $this->thumbnailRule($request),
            'description'    => 'nullable|string',
            'video_url'      => 'nullable|string',
            'released_at'    => 'nullable|date',
            'aired_at'       => 'nullable|date',
        ]);

        $oldThumbnail = $episode->getRawOriginal('thumbnail');

        if ($request->hasFile('thumbnail')) {
            $data['thumbnail'] = $request->file('thumbnail')->store('thumbnails', 'public');
        } elseif (array_key_exists('thumbnail', $data) && $data['thumbnail'] === $episode->thumbnail) {
            // The admin form echoes back the resolved URL of an unchanged thumbnail —
            // keep the stored relative path rather than overwriting it with the full URL.
            unset($data['thumbnail']);
        }

        $episode->update($data);

        if (array_key_exists('thumbnail', $data)) {
            $this->deleteStoredThumbnail($oldThumbnail);
        }

        return response()->json($episode);
    }

    // DELETE /api/admin/episodes/{id}
    public function deleteEpisode(Episode $episode)
    {
        $thumbnail = $episode->getRawOriginal('thumbnail');
        $episode->delete();
        $this->deleteStoredThumbnail($thumbnail);
        return response()->json(['message' => 'Episode deleted']);
    }

    // A thumbnail is either an uploaded image or a URL (e.g. auto-filled from NTV VOD / YouTube).
    private function thumbnailRule(Request $request): string
    {
        return $request->hasFile('thumbnail') ? 'image|max:2048' : 'nullable|string|max:2048';
    }

    // Only files we stored ourselves are deleted — external URLs are left alone.
    private function deleteStoredThumbnail(?string $path): void
    {
        if ($path && !Str::startsWith($path, ['http://', 'https://'])) {
            Storage::disk('public')->delete($path);
        }
    }
}
