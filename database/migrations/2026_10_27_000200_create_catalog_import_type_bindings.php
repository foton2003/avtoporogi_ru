<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_import_type_bindings', function (Blueprint $table): void {
            $table->id();
            $table->string('source', 64)->default('catalog');
            $table->string('label', 500);
            $table->char('label_key', 64);
            $table->foreignId('part_type_id')->constrained()->restrictOnDelete();
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at');
            $table->unique(['source', 'label_key']);
        });
        Schema::create('catalog_import_configuration_targets', function (Blueprint $table): void {
            $table->id();
            $table->string('source', 64)->default('catalog');
            $table->string('label', 500);
            $table->char('label_key', 64);
            $table->foreignId('part_type_id')->constrained()->restrictOnDelete();
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at');
            $table->unique(['source', 'label_key', 'part_type_id'], 'catalog_config_targets_binding_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_import_configuration_targets');
        Schema::dropIfExists('catalog_import_type_bindings');
    }
};
