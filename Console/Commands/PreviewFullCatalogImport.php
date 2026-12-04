<?php

namespace App\Console\Commands;

use App\Models\ImportRun;
use App\Services\Catalog\CatalogConfigurationInstallation;
use App\Services\Catalog\CatalogConfigurationSource;
use App\Services\Catalog\CatalogImportProtections;
use App\Services\Import\CatalogImportConfigurationPlan;
use App\Services\Import\CatalogImportProductPlan;
use App\Services\Import\CatalogImportVariantPlan;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PreviewFullCatalogImport extends Command
{
    protected $signature = 'catalog-import:preview-full {excel} {csv} {--details : Include all exceptions and archive evidence}';

    protected $description = 'Read-only FULL preview of the supplied sources; never creates an ImportRun or installs a matrix.';

    public function handle(): int
    {
        if (DB::transactionLevel() === 0 && DB::getDriverName() === 'mysql') {
            DB::statement('SET TRANSACTION READ ONLY');
        }
        DB::beginTransaction();
        try {
            $excel = (string) $this->argument('excel');
            $csv = (string) $this->argument('csv');
            $products = app(CatalogImportProductPlan::class)->full($excel, csvPath: $csv);
            $configurations = app(CatalogImportConfigurationPlan::class)->plan($products, $csv);
            $rows = app(CatalogConfigurationInstallation::class)->scopedRows($csv, $products['blocked_types']);
            $installation = app(CatalogConfigurationInstallation::class)->preview($rows, $products['blocked_types']);
            $isolation = app(CatalogImportProtections::class)->installation($rows, array_keys($products['full_scope']['preserve']), $products['blocked_types']);
            $variants = app(CatalogImportVariantPlan::class)->plan($csv, 'full', $products);
            $active = ImportRun::where('type', 'catalog')->whereIn('status', ['running', 'running_rows', 'paused', 'processing_images'])
                ->get(['id', 'status']);
            $allowed = $products['execution_allowed'] && $configurations['execution_allowed'] && $variants['valid'] && $isolation['blocked_types'] === [];
            $schemaReady = \Illuminate\Support\Facades\Schema::hasColumns('products', ['import_title_override', 'import_price_override'])
                && \Illuminate\Support\Facades\Schema::hasColumn('product_variants', 'import_price_override');
            $pendingVehicles = count(array_filter($products['new_vehicle_identities'], fn ($v) => $v['decision'] === 'pending'));
            $ready = $allowed && $active->isEmpty() && $schemaReady && $pendingVehicles === 0;
            $report = [
                'result' => $ready ? 'READY' : 'BLOCKED', 'execution_allowed' => $allowed,
                'schema_ready' => $schemaReady, 'excel_complete' => $products['excel_complete'], 'database' => DB::connection()->getDatabaseName(),
                'files' => ['excel' => $products['file'], 'csv_sha256' => hash_file('sha256', $csv)],
                'products' => $products['execution_counts'], 'variants' => $variants['counts'],
                'matrix' => ['valid' => $configurations['valid'], 'errors' => $configurations['diagnostics']['errors'],
                    'added' => count($installation['added']), 'retired' => count($installation['retired']),
                    'prices_changed' => count($installation['price_conflicts']), 'isolation' => $isolation],
                'identity_diagnostics' => $this->option('details') ? $products['diagnostics'] : array_replace($products['diagnostics'], ['errors' => array_slice($products['diagnostics']['errors'], 0, 25)]), 'variant_diagnostics' => $variants['diagnostics'],
                'preserved_by_reason' => array_count_values($products['full_scope']['preserve']),
                'active_imports' => $active->toArray(),
                'new_vehicle_identities' => $products['new_vehicle_identities'],
                'blocked_types' => $products['blocked_types'],
                'pending_vehicle_confirmations' => $pendingVehicles,
            ];
            if ($this->option('details')) {
                $report['exceptions'] = $products['exceptions'];
                $report['preserved_products'] = $products['full_scope']['preserve'];
                $report['preserved_details'] = $products['preserved_details'];
                $report['archive_evidence'] = $products['full_scope']['archives'];
            }
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return $ready ? self::SUCCESS : self::FAILURE;
        } finally {
            DB::rollBack();
        }
    }
}
