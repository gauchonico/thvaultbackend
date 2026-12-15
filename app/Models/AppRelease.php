<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class AppRelease extends Model
{
    public const PLATFORMS = ['android_tv'];

    protected $fillable = ['platform', 'version_name', 'version_code', 'file_path', 'file_size', 'sha256', 'notes', 'is_published'];

    protected $casts = [
        'version_code' => 'integer',
        'file_size'    => 'integer',
        'is_published' => 'boolean',
    ];

    protected $hidden = ['file_path'];

    protected $appends = ['download_url', 'file_name'];

    // APKs live on the public disk (object storage in production), so downloads
    // go straight to storage rather than through PHP.
    public static function disk(): string
    {
        return 'public';
    }

    public function getDownloadUrlAttribute(): string
    {
        return Storage::disk(self::disk())->url($this->file_path);
    }

    public function getFileNameAttribute(): string
    {
        return basename($this->file_path);
    }

    public function scopeLatestPublished($query, string $platform)
    {
        return $query->where('platform', $platform)->where('is_published', true)->orderByDesc('version_code');
    }
}
