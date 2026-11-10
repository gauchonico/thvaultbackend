<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class EpaperEdition extends Model
{
    protected $fillable = [
        'publication_id', 'issue_date', 'title', 'cover', 'file_path', 'file_size',
        'page_count', 'access_level', 'is_published', 'text_status', 'text_pages', 'text_error', 'text_indexed_at',
        'ocr_pages_total', 'ocr_pages_done', 'ocr_file_uri', 'ocr_file_expires_at',
    ];

    protected $casts = [
        'issue_date'   => 'date:Y-m-d',
        'file_size'    => 'integer',
        'page_count'   => 'integer',
        'is_published' => 'boolean',
        'text_pages'   => 'integer',
        'text_indexed_at' => 'datetime',
        'ocr_pages_total' => 'integer',
        'ocr_pages_done' => 'integer',
        'ocr_file_expires_at' => 'datetime',
    ];

    // The PDF is only ever streamed through the API (after an access check), never linked.
    protected $hidden = ['file_path', 'ocr_file_uri', 'ocr_file_expires_at'];

    /** Disk for edition PDFs. Point EPAPER_DISK at a private bucket to keep them off the public one. */
    public static function disk(): string
    {
        return config('filesystems.epaper_disk', 'public');
    }

    public function getCoverAttribute(?string $value): ?string
    {
        if (!$value) return null;
        return Str::startsWith($value, ['http://', 'https://']) ? $value : Storage::disk('public')->url($value);
    }

    public function pages(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(EpaperPage::class)->orderBy('page_number');
    }

    /** Its words have been read, so it can be searched in the reader. */
    public function isSearchable(): bool
    {
        return $this->text_status === 'done' && $this->text_pages > 0;
    }

    public function publication(): BelongsTo
    {
        return $this->belongsTo(Publication::class);
    }

    /**
     * Same rules as shows: Free = any signed-in account, Subscribers = a paid plan.
     * Admins can always read (they preview uploads from the console).
     *
     * @return array{has_access: bool, reason: ?string}
     */
    public function accessFor(?User $user): array
    {
        if (!$user) {
            return ['has_access' => false, 'reason' => 'login'];
        }
        if ($user->seesAllContent() || $this->access_level === 'free' || $user->isPaidSubscriber()) {
            return ['has_access' => true, 'reason' => null];
        }

        return ['has_access' => false, 'reason' => 'subscribe'];
    }
}
