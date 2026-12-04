<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('import_row_receipts')) {
            Schema::create('import_row_receipts', function (Blueprint $table): void {
                $table->foreignId('import_run_id')->constrained()->cascadeOnDelete();
                $table->unsignedInteger('row_offset');
                $table->string('outcome', 16);
                $table->primary(['import_run_id', 'row_offset']);
            });
        }
    }

    public function down(): void
    {
        // Retain durable receipts for safe roll-forward after code rollback.
    }
};
