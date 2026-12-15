<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ChunkedUploads;
use App\Http\Controllers\Controller;
use App\Models\AppRelease;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

// App downloads (the Android TV APK): uploaded by staff, offered on the website,
// and checked by the TV app itself to offer updates.
class AppReleaseController extends Controller
{
    use ChunkedUploads;

    // GET /api/app-releases/latest?platform=android_tv (public): the newest published build, or null.
    public function latest(Request $request)
    {
        $platform = in_array($request->query('platform'), AppRelease::PLATFORMS, true)
            ? $request->query('platform')
            : 'android_tv';

        $release = AppRelease::latestPublished($platform)->first();

        return $release
            ? response()->json($release)
            : response('null', 200)->header('Content-Type', 'application/json');
    }

    // GET /api/admin/app-releases
    public function index()
    {
        return response()->json(AppRelease::orderByDesc('version_code')->get());
    }

    // POST /api/admin/app-releases/uploads — start a chunked APK upload
    public function startUpload()
    {
        return response()->json(['upload_id' => (string) Str::uuid(), 'chunk_size' => $this->chunkSize()]);
    }

    // POST /api/admin/app-releases/uploads/{uploadId}/chunks
    public function uploadChunk(Request $request, string $uploadId)
    {
        abort_unless(Str::isUuid($uploadId), 404);

        $data = $request->validate([
            'index' => 'required|integer|min:0|max:1999',
            'chunk' => 'required|file',
        ]);

        $request->file('chunk')->storeAs($this->uploadDir($uploadId), (string) $data['index'], AppRelease::disk());

        return response()->json(['received' => $data['index']]);
    }

    // DELETE /api/admin/app-releases/uploads/{uploadId}
    public function cancelUpload(string $uploadId)
    {
        abort_unless(Str::isUuid($uploadId), 404);
        Storage::disk(AppRelease::disk())->deleteDirectory($this->uploadDir($uploadId));

        return response()->json(['message' => 'Upload cancelled']);
    }

    // POST /api/admin/app-releases — join the uploaded APK and save the release
    public function store(Request $request)
    {
        $data = $request->validate([
            'platform'     => ['required', Rule::in(AppRelease::PLATFORMS)],
            'version_name' => ['required', 'string', 'max:32', 'regex:/^\d+(\.\d+){0,3}([-+][0-9A-Za-z.]+)?$/'],
            'version_code' => [
                'required', 'integer', 'min:1', 'max:2100000000',
                Rule::unique('app_releases')->where('platform', $request->input('platform')),
            ],
            'notes'        => 'nullable|string|max:2000',
            'is_published' => 'sometimes|boolean',
            'upload_id'    => 'required|uuid',
            'total_chunks' => 'required|integer|min:1|max:2000',
        ], [
            'version_code.unique' => 'There is already a release with that version code. Each build needs a higher one.',
            'version_name.regex'  => 'Use a version like 1.2.0.',
        ]);

        $name = 'nmg-superapp-tv-' . $data['version_name'] . '-' . $data['version_code'] . '.apk';
        $file = $this->joinChunks(
            AppRelease::disk(),
            $this->uploadDir($data['upload_id']),
            $data['total_chunks'],
            "apps/{$data['platform']}/$name",
            // An APK is a zip file: it starts with "PK\x03\x04".
            fn (string $head) => str_starts_with($head, "PK\x03\x04") ? null : 'That file is not an APK.',
            ['ContentType' => 'application/vnd.android.package-archive', 'ContentDisposition' => 'attachment; filename="' . $name . '"'],
            label: 'APK',
        );
        if (is_string($file)) {
            return response()->json(['message' => $file], 422);
        }

        $release = AppRelease::create([
            ...collect($data)->only(['platform', 'version_name', 'version_code', 'notes'])->all(),
            'is_published' => $request->boolean('is_published'),
            'file_path'    => $file['path'],
            'file_size'    => $file['size'],
            'sha256'       => $file['sha256'],
        ]);

        return response()->json($release, 201);
    }

    // PUT /api/admin/app-releases/{appRelease} — notes and publishing (the file can't change)
    public function update(Request $request, AppRelease $appRelease)
    {
        $data = $request->validate([
            'version_name' => ['sometimes', 'string', 'max:32', 'regex:/^\d+(\.\d+){0,3}([-+][0-9A-Za-z.]+)?$/'],
            'notes'        => 'nullable|string|max:2000',
            'is_published' => 'sometimes|boolean',
        ]);

        $appRelease->update($data);

        return response()->json($appRelease->fresh());
    }

    // DELETE /api/admin/app-releases/{appRelease}
    public function destroy(AppRelease $appRelease)
    {
        Storage::disk(AppRelease::disk())->delete($appRelease->file_path);
        $appRelease->delete();

        return response()->json(['message' => 'Release deleted']);
    }

    private function uploadDir(string $uploadId): string
    {
        return "apps/uploads/$uploadId";
    }
}
