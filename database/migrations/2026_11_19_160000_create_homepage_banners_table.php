<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('homepage_banners', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('desktop_image_path', 1024)->nullable();
            $table->string('mobile_image_path', 1024)->nullable();
            $table->string('alt_text')->nullable();
            $table->string('link_url', 2048)->nullable();
            $table->boolean('open_in_new_tab')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
            $table->index(['is_active', 'position']);
        });

        DB::table('homepage_sections')->insertOrIgnore([
            'code' => 'banners',
            'title' => null,
            'is_active' => true,
            'position' => 15,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('homepage_banners');
        DB::table('homepage_sections')->where('code', 'banners')->delete();
    }
};
