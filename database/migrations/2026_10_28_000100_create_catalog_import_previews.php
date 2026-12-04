<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_import_previews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('import_run_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->char('upload_key', 64)->nullable()->unique();
            $table->string('state', 24)->default('new');
            $table->unsignedInteger('revision')->default(0);
            $table->unsignedInteger('progress')->default(0);
            $table->string('stage')->nullable();
            $table->uuid('lease')->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->json('decisions')->nullable();
            $table->char('prepared_decisions_hash', 64)->nullable();
            $table->json('summary')->nullable();
            $table->string('report_path')->nullable();
            $table->char('report_hash', 64)->nullable();
            $table->string('errors_path')->nullable();
            $table->char('errors_hash', 64)->nullable();
            $table->text('error')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
        Schema::create('catalog_import_preview_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('preview_id')->constrained('catalog_import_previews')->cascadeOnDelete();
            $table->string('kind', 24);
            $table->unsignedInteger('position');
            $table->json('payload');
            $table->index(['preview_id', 'kind', 'position'], 'catalog_preview_rows_page');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_import_preview_rows');
        Schema::dropIfExists('catalog_import_previews');
    }
};
