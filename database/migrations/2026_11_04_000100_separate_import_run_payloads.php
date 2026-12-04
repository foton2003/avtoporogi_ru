<?php

use App\Services\Catalog\CatalogImportDatabaseGuards;
use App\Services\Import\ImportRunPayloads;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('import_run_payloads')) {
            Schema::create('import_run_payloads', function (Blueprint $table): void {
                $table->foreignId('import_run_id')->constrained()->cascadeOnDelete();
                $table->string('field', 32);
                $table->longText('payload');
                $table->char('sha256', 64);
                $table->primary(['import_run_id', 'field']);
            });
        }
        app(ImportRunPayloads::class)->installParentGuards();
        // Versioned trigger is installed before dropping the old one (MySQL DDL is not transactional).
        app(CatalogImportDatabaseGuards::class)->upgradeProductArchiveGuard();
    }

    public function down(): void
    {
        // Keep the additive table and v4 guard until every payload has been restored.
        // This makes rollback repeatable and prevents a failed/partial rollback from losing a plan.
        DB::table('import_run_payloads')->select('import_run_id')->distinct()->orderBy('import_run_id')
            ->chunk(50, fn ($rows) => $rows->each(fn ($row) => app(ImportRunPayloads::class)->migrate($row->import_run_id, restore: true)));
        app(CatalogImportDatabaseGuards::class)->restoreLegacyProductArchiveGuard();
    }
};
