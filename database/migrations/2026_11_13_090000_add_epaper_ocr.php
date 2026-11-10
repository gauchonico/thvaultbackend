<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Scanned editions have no text layer; their pages are read by OCR, a few at a
        // time, by the scheduled epaper:index. text_status is 'ocr' while that runs.
        Schema::table('epaper_editions', function (Blueprint $table) {
            $table->unsignedSmallInteger('ocr_pages_total')->nullable()->after('text_indexed_at');
            $table->unsignedSmallInteger('ocr_pages_done')->default(0)->after('ocr_pages_total');
            // The PDF uploaded to the OCR provider (Gemini keeps files for 48 hours).
            $table->string('ocr_file_uri')->nullable()->after('ocr_pages_done');
            $table->timestamp('ocr_file_expires_at')->nullable()->after('ocr_file_uri');
        });

        // text: from the PDF's text layer; ocr: read off the page image (may contain mistakes).
        Schema::table('epaper_pages', function (Blueprint $table) {
            $table->string('source', 8)->default('text')->after('word_count');
        });
    }

    public function down(): void
    {
        Schema::table('epaper_pages', fn (Blueprint $table) => $table->dropColumn('source'));
        Schema::table('epaper_editions', fn (Blueprint $table) => $table->dropColumn(['ocr_pages_total', 'ocr_pages_done', 'ocr_file_uri', 'ocr_file_expires_at']));
    }
};
