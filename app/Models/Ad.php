<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Ad extends Model
{
    public const PLACEMENTS = ['preroll', 'midroll'];

    protected $fillable = ['title', 'video', 'is_active', 'placement', 'midroll_after_seconds', 'midroll_every_seconds'];

    protected $casts = [
        'is_active' => 'boolean',
        'midroll_after_seconds' => 'integer',
        'midroll_every_seconds' => 'integer',
    ];

    public function getVideoAttribute(?string $value): ?string
    {
        if (!$value) return null;
        return Str::startsWith($value, ['http://', 'https://']) ? $value : Storage::disk('public')->url($value);
    }
}
