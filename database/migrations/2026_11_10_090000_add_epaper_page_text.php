<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The words on each printed page, read from the PDF's text layer.
        Schema::create('epaper_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('epaper_edition_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('page_number');
            $table->longText('text');
            $table->unsignedInteger('word_count')->default(0);
            $table->timestamps();

            $table->unique(['epaper_edition_id', 'page_number']);
        });

        // pending → processing → done | no_text | failed
        Schema::table('epaper_editions', function (Blueprint $table) {
            $table->string('text_status', 16)->default('pending')->after('is_published');
            $table->unsignedSmallInteger('text_pages')->default(0)->after('text_status');
            $table->string('text_error')->nullable()->after('text_pages');
            $table->timestamp('text_indexed_at')->nullable()->after('text_error');
            $table->index('text_status');
        });
    }

    public function down(): void
    {
        Schema::table('epaper_editions', function (Blueprint $table) {
            $table->dropIndex(['text_status']);
            $table->dropColumn(['text_status', 'text_pages', 'text_error', 'text_indexed_at']);
        });
        Schema::dropIfExists('epaper_pages');
    }
};
