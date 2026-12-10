<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // The guest menu's photos, laid out like the printed e-menu: per category one large photo of a featured dish with
    // its name on a ribbon, a story box, and a small captioned photo. Kept by back office in the app only (SyncMenu
    // leaves them alone); the files are on config('ordering.menu_photo_disk').
    public function up(): void
    {
        Schema::table('menu_categories', function (Blueprint $table) {
            $table->string('photo_path')->nullable();
            $table->string('photo_title', 60)->nullable();
            $table->string('photo_subtitle', 80)->nullable();
            $table->string('story_title', 60)->nullable();
            $table->string('story_text', 400)->nullable();
            $table->string('side_photo_path')->nullable();
            $table->string('side_caption', 60)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('menu_categories', function (Blueprint $table) {
            $table->dropColumn(['photo_path', 'photo_title', 'photo_subtitle', 'story_title', 'story_text', 'side_photo_path', 'side_caption']);
        });
    }
};
