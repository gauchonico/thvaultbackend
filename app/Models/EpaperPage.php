<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EpaperPage extends Model
{
    protected $fillable = ['epaper_edition_id', 'page_number', 'text', 'word_count', 'source'];

    protected $casts = ['page_number' => 'integer', 'word_count' => 'integer'];

    public function edition()
    {
        return $this->belongsTo(EpaperEdition::class, 'epaper_edition_id');
    }
}
