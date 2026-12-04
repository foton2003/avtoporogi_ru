<?php

namespace App\Services\Import;

use App\Models\CatalogConfiguration;
use App\Models\PartType;
use App\Models\Product;
use App\Services\Catalog\CatalogConfigurationInstallation;
use App\Services\Catalog\CatalogConfigurationSource;
use App\Services\Catalog\CatalogImportProtections;
use App\Services\SpreadsheetReader;
use App\Support\CatalogText;
use RuntimeException;

/** Excel assortment identities only: never a CSV, variant, price or authorization plan. */
final class CatalogImportProductPlan
{
    public function __construct(
        private readonly SpreadsheetReader $reader,
        private readonly CatalogImportExpectedProducts $expectedProducts,
    ) {}

    private function applyPolicy(...$arguments): array
    {
        return CatalogImportTiming::measure('full.assortment', fn () => app(CatalogImportAssortmentPolicy::class)->apply(...$arguments));
    }

    public function plan(string $xlsxPath, string $source = 'catalog', bool $allowEmpty = false): array
    {
        app(CatalogImportTypeSchema::class)->refresh();
        $source = CatalogText::normKey($source ?: 'catalog', 'catalog', 60);
        $sha256 = is_file($xlsxPath) ? hash_file('sha256', $xlsxPath) : false;
        if (! is_string($sha256)) {
            throw new RuntimeException('Не удалось прочитать исходный XLSX.');
        }
        $sheet = $this->reader->sheetName($xlsxPath);
        $headers = $this->reader->readMergedDetailHeaders($xlsxPath);
        $skipped = [];
        $rows = (function () use ($xlsxPath, &$skipped): iterable {
            foreach ($this->reader->catalogRows($xlsxPath) as $entry) {
                if ($entry['row'] === null) {
                    $skipped[] = ['row' => $entry['number'], 'reason' => $entry['reason']];

                    continue;
                }
                yield $entry['row'] + ['_row_number' => $entry['number']];
            }
        })();
        $calculation = $this->expectedProducts->collect($rows, $headers, $source, strict: false, allowEmpty: $allowEmpty);
        if (! hash_equals($sha256, (string) hash_file('sha256', $xlsxPath))) {
            throw new RuntimeException('XLSX изменился во время расчёта. Повторите предпросмотр.');
        }
        $expected = $calculation['products'];
        $missing = [];
        $errors = $calculation['identity_errors'];
        $errorCount = $calculation['identity_error_count'];
        $missingTypes = [];
        Product::withTrashed()->where('import_source', $source)->whereNotNull('import_key')
            ->with('partType:id,full_slug')->select(['id', 'part_type_id', 'import_key', 'slug', 'status', 'deleted_at', 'publication_override'])
            ->chunkById(500, function ($products) use (&$expected, &$missing, &$missingTypes, $calculation): void {
                foreach ($products as $product) {
                    $present = isset($expected[$product->import_key]);
                    // Final snapshot publication excludes absent soft-deleted products.
                    if (! $present && $product->trashed()) {
                        continue;
                    }
                    $archived = $product->status->value === 'archived';
                    $manualHide = in_array($product->publication_override, ['archived', 'draft'], true);
                    $state = $product->trashed() ? 'deleted' : ($archived ? 'archived' : 'existing');
                    if ($present) {
                        $action = $manualHide ? 'preserve_manual' : (($archived || $product->trashed()) ? 'reactivate' : 'keep');
                    } else {
                        $action = $archived ? 'keep_archived' : ($product->publication_override === 'draft' ? 'preserve_manual' : 'archive');
                    }
                    $record = [
                        'product_id' => $product->id, 'slug' => $product->slug,
                        'current_status' => $product->status->value, 'state' => $state, 'action' => $action,
                        'restore_deleted' => $present && $product->trashed(),
                        'publication_override' => $product->publication_override,
                    ];
                    if ($present) {
                        $expected[$product->import_key] += $record;
                    } else {
                        $missing[] = ['import_key' => $product->import_key,
                            'part_type_full_slug' => $product->partType?->full_slug] + $record;
                        if (! in_array($product->partType?->full_slug, $calculation['required_part_types'], true)) {
                            $missingTypes[$product->partType?->full_slug ?? '(missing)'] = true;
                        }
                    }
                }
            });
        foreach ($expected as &$record) {
            $record += ['product_id' => null, 'slug' => null, 'current_status' => null,
                'state' => 'new', 'action' => 'create', 'restore_deleted' => false, 'publication_override' => null];
        }
        unset($record);
        $expected = array_values($expected);
        $all = collect([...$expected, ...$missing]);
        $resolvedExpected = collect($expected)->where('state', '!=', 'unresolved');
        $resolvedAll = $all->where('state', '!=', 'unresolved');

        foreach (array_keys($missingTypes) as $path) {
            $errors[] = ['code' => 'type_structure_change', 'part_type_full_slug' => $path,
                'message' => 'Исторический тип отсутствует в колонках Excel; требуется отдельное решение по ассортименту.'];
            $errorCount++;
        }
        if ($skipped !== []) {
            $errors[] = ['code' => 'incomplete_source_rows', 'message' => 'Неполные строки не доказывают исчезновение автомобилей. Автоматическое архивирование не подтверждено.'];
            $errorCount += count($skipped);
        }
        $valid = $errorCount === 0;

        $report = [
            'version' => 1,
            'purpose' => 'excel_assortment_only',
            'valid' => $valid,
            'source' => $source,
            'file' => ['name' => basename($xlsxPath), 'sha256' => $sha256, 'sheet' => $sheet],
            'counts' => [
                'expected' => count($expected), 'new' => collect($expected)->where('state', 'new')->count(),
                'existing' => collect($expected)->where('product_id', '!=', null)->where('state', '!=', 'unresolved')->count(),
                'archived' => $resolvedExpected->where('current_status', 'archived')->count(),
                'reactivate' => $resolvedAll->where('action', 'reactivate')->count(),
                'restore_deleted' => $resolvedAll->where('restore_deleted', true)->count(),
                'missing' => count($missing), 'archive' => $all->where('action', 'archive')->count(),
                'already_archived' => $all->where('action', 'keep_archived')->count(),
                'preserve_manual' => $all->where('action', 'preserve_manual')->count(),
                'unresolved' => collect($expected)->where('state', 'unresolved')->count(),
                'historical_matches' => collect($expected)->where('identity_match', 'historical')->whereNotNull('product_id')->where('state', '!=', 'unresolved')->count(),
                'historical_description_matches' => collect($expected)->where('historical_description_match', true)->where('state', '!=', 'unresolved')->count(),
            ],
            // Include zero-positive columns: real import checks every header type.
            'required_part_types' => $calculation['required_part_types'],
            'type_bindings' => array_replace(array_fill_keys($calculation['required_part_types'], null),
                PartType::withTrashed()->whereIn('full_slug', $calculation['required_part_types'])->pluck('id', 'full_slug')->all()),
            'expected_products' => $expected,
            'missing_products' => $missing,
            'diagnostics' => [
                'accepted_rows' => $calculation['accepted_rows'], 'skipped_rows' => $skipped,
                'duplicate_vehicle_rows' => $calculation['duplicate_vehicle_rows'],
                'duplicate_positive_cells' => $calculation['duplicate_positive_cells'],
                'errors' => $errors, 'error_count' => $errorCount,
                'identity_error_count' => $calculation['identity_error_count'],
                'counts_by_code' => $calculation['identity_error_codes'] + [
                    'type_structure_change' => count($missingTypes), 'incomplete_source_rows' => count($skipped),
                ],
                'automatic_archiving_safe' => $valid,
            ],
        ];
        if (! $valid) {
            $report['candidate_counts'] = $report['counts'];
            $report['counts']['new'] = null;
            $report['counts']['archive'] = null;
        }

        return $report;
    }

    /** Execution with explicit exceptions does not claim complete Excel correspondence. */
    public function full(string $xlsxPath, string $source = 'catalog', bool $materialized = false, ?string $csvPath = null, array $vehicleDecisions = [], bool $archiveMissing = true): array
    {
        CatalogImportFormat::calculationBudget();
        ksort($vehicleDecisions);
        $inputs = [$xlsxPath, is_file($xlsxPath) ? hash_file('sha256', $xlsxPath) : null,
            $csvPath, $csvPath && is_file($csvPath) ? hash_file('sha256', $csvPath) : null,
            $source, $materialized, $vehicleDecisions, $archiveMissing];

        return app(CatalogImportStartPreparation::class)->remember($inputs, function () use ($xlsxPath, $source, $materialized, $csvPath, $vehicleDecisions, $archiveMissing): array {
            if ($csvPath !== null) {
                return app(CatalogImportTypeSchema::class)->withCsv($csvPath, fn () => $this->fullDeclared($xlsxPath, $source, $materialized, $csvPath, $vehicleDecisions, $archiveMissing));
            }

            return $this->fullDeclared($xlsxPath, $source, $materialized, vehicleDecisions: $vehicleDecisions, archiveMissing: $archiveMissing);
        });
    }

    private function fullDeclared(string $xlsxPath, string $source, bool $materialized, ?string $csvPath = null, array $vehicleDecisions = [], bool $archiveMissing = true): array
    {
        $plan = CatalogImportTiming::measure('full.identities', fn () => $this->plan($xlsxPath, $source, allowEmpty: true));
        $blocked = [];
        $errors = [];
        $typeAbsenceProofs = [];
        if ($csvPath !== null) {
            $csv = app(CatalogConfigurationSource::class)->inspect($csvPath);
            $targets = [];
            foreach ($csv['rows'] as $row) {
                foreach (CatalogConfigurationSource::targetPaths($row) as $path) {
                    $targets[$path] = true;
                }
            }
            $blocked = $csv['blocked_types'];
            $errors = $csv['errors'];
            foreach ($plan['required_part_types'] as $type) {
                if (! isset($targets[$type])) {
                    $blocked[] = $type;
                    $sourceHeaders = array_values(array_filter($this->reader->readMergedDetailHeaders($xlsxPath), fn ($h) => ($h['structural_path'] ?? null) === $type));
                    $errors[] = ['code' => 'missing_type', 'part_type_full_slug' => $type, 'field' => 'configuration',
                        'rows' => [1, 2], 'columns' => array_map(fn ($h) => CatalogImportCell::column($h['index']), $sourceHeaders),
                        'message' => 'В CSV нет корректных обязательных конфигураций типа '.$type.'.',
                        'source_headers' => $sourceHeaders,
                        'action' => 'Сохранить все зависимые товары без изменений.'];
                }
            }
            $orphans = [];
            foreach (array_keys($targets) as $type) {
                if (! in_array($type, $plan['required_part_types'], true)) {
                    $blocked[] = $type;
                }
            }
            foreach ($csv['rows'] as $row) {
                $rowTargets = CatalogConfigurationSource::targetPaths($row);
                $unrepresented = ($row['target_evidence'] ?? null) === 'approved_configuration_targets'
                    ? array_diff($rowTargets, $plan['required_part_types'])
                    : (array_intersect($rowTargets, $plan['required_part_types']) === [] ? [$row['type']] : []);
                foreach ($unrepresented as $type) {
                    $orphans[$type]['labels'][$row['group']] = true;
                    $orphans[$type]['rows'][$row['row']] = true;
                }
            }
            foreach ($orphans as $type => $origin) {
                $errors[] = ['code' => 'orphan_csv_type', 'field' => 'Название', 'part_type_full_slug' => $type,
                    'message' => 'Группа CSV не имеет доказанного соответствия товарной колонке Excel: '.$type.'.',
                    'source_labels' => array_keys($origin['labels']), 'rows' => array_keys($origin['rows']),
                    'action' => 'Не устанавливать и не изменять конфигурации этого типа.'];
            }
            if ($csv['global_error']) {
                $blocked = [...$blocked, ...$plan['required_part_types']];
            }
            $schemaTypes = app(CatalogImportTypeSchema::class)->types();
            $claims = [];
            $unknownClaim = $csv['global_error'];
            foreach ($csv['rows'] as $row) {
                $claims = [...$claims, ...(($row['target_evidence'] ?? null) === 'approved_configuration_targets'
                    ? CatalogConfigurationSource::targetPaths($row) : [$row['type']])];
                if (isset($orphans[$row['type']]) && ! isset($schemaTypes[$row['type']]['id'])) {
                    $unknownClaim = true;
                }
            }
            foreach ($csv['errors'] as $error) {
                $claims = [...$claims, ...($error['affected_types'] ?? []), ...array_filter([$error['part_type_full_slug'] ?? null])];
                $unknownClaim = $unknownClaim || (($error['part_type_full_slug'] ?? null) === null && ($error['affected_types'] ?? []) === []);
            }
            $historicalMatrixTypes = array_fill_keys(CatalogConfiguration::query()->distinct()->pluck('part_type_id')->all(), true);
            if (! $unknownClaim) {
                foreach (array_unique(array_column($plan['missing_products'], 'part_type_full_slug')) as $path) {
                    if (! $path || ! isset($schemaTypes[$path]['id']) || ! isset($historicalMatrixTypes[$schemaTypes[$path]['id']])) {
                        continue;
                    }
                    $related = false;
                    foreach ([...$plan['required_part_types'], ...$claims] as $declared) {
                        $related = $related || $declared === $path || str_starts_with($declared, $path.'/') || str_starts_with($path, $declared.'/');
                    }
                    if (! $related) {
                        $typeAbsenceProofs[$path] = ['code' => 'absent_type_in_paired_snapshot',
                            'part_type_full_slug' => $path, 'part_type_id' => $schemaTypes[$path]['id'],
                            'excel_sha256' => $plan['file']['sha256'], 'csv_sha256' => hash_file('sha256', $csvPath)];
                    }
                }
            }
            $removedDiagnostics = 0;
            $plan['diagnostics']['errors'] = array_values(array_filter($plan['diagnostics']['errors'], function ($error) use ($typeAbsenceProofs, &$removedDiagnostics): bool {
                $proved = $error['code'] === 'type_structure_change' && isset($typeAbsenceProofs[$error['part_type_full_slug']]);
                $removedDiagnostics += (int) $proved;

                return ! $proved;
            }));
            $plan['diagnostics']['error_count'] -= $removedDiagnostics;
            $plan['diagnostics']['counts_by_code']['type_structure_change'] -= $removedDiagnostics;
            $plan['valid'] = $plan['diagnostics']['error_count'] === 0;

        }
        $result = $this->applyPolicy($plan, $xlsxPath, $materialized, array_unique($blocked), $errors, vehicleDecisions: $vehicleDecisions, typeAbsenceProofs: $typeAbsenceProofs);
        if ($csvPath !== null) {
            $isolation = app(CatalogImportProtections::class)->installation(
                app(CatalogConfigurationInstallation::class)->scopedRows($csvPath, $result['blocked_types']),
                array_keys($result['full_scope']['preserve']), $result['blocked_types']);
            $additional = array_values(array_diff($isolation['blocked_types'], $result['blocked_types']));
            if ($additional !== []) {
                foreach ($additional as $type) {
                    $errors[] = ['code' => 'shared_configuration_hold', 'field' => 'configuration', 'part_type_full_slug' => $type,
                        'message' => 'Общая матрица типа используется сохраняемыми историческими товарами.',
                        'action' => 'Сохранить матрицу и все товары зависимого типа.'];
                }
                $result = $this->applyPolicy($plan, $xlsxPath, $materialized,
                    array_unique([...$blocked, ...$additional]), $errors, vehicleDecisions: $vehicleDecisions, typeAbsenceProofs: $typeAbsenceProofs);
            }
        }
        if ($csvPath !== null && $result['execution_products'] !== []) {
            $variants = CatalogImportTiming::measure('full.variants', fn () => app(CatalogImportVariantPlan::class)->plan($csvPath, 'full', $result, includeProducts: true, includeFingerprints: false));
            $badProducts = array_values(array_filter(array_column(array_filter($variants['product_outcomes'] ?? [],
                fn ($o) => $o['counts']['products_unresolved'] > 0), 'product_id')));
            $badTypes = array_keys($variants['type_errors'] ?? []);
            if ($badProducts !== [] || $badTypes !== []) {
                foreach ($variants['diagnostics']['errors'] as $error) {
                    if (($error['severity'] ?? '') === 'error') {
                        $errors[] = $error + ['field' => 'variants', 'action' => 'Сохранить ошибочный товар и связанные данные.'];
                    }
                }
                $result = $this->applyPolicy($plan, $xlsxPath, $materialized,
                    array_unique([...$result['blocked_types'], ...$badTypes]), $errors, $badProducts, $vehicleDecisions, $typeAbsenceProofs);
                // A preserved product also holds shared configurations it depends on.
                $isolation = app(CatalogImportProtections::class)->installation(
                    app(CatalogConfigurationInstallation::class)->scopedRows($csvPath, $result['blocked_types']),
                    array_keys($result['full_scope']['preserve']), $result['blocked_types']);
                if ($isolation['blocked_types'] !== []) {
                    $result = $this->applyPolicy($plan, $xlsxPath, $materialized,
                        array_unique([...$result['blocked_types'], ...$isolation['blocked_types']]), $errors, $badProducts, $vehicleDecisions, $typeAbsenceProofs);
                }
            }
        }
        if (! $archiveMissing) {
            foreach ($result['missing_products'] as &$missing) {
                if (! isset($result['full_scope']['preserve'][$missing['product_id']])) {
                    $result['full_scope']['preserve'][$missing['product_id']] = 'partial_absence_ignored';
                    $missing['action'] = 'preserve_partial';
                    $missing['reason'] = 'partial_absence_ignored';
                    $result['preserved_details'][] = ['product_id' => $missing['product_id'], 'import_key' => $missing['import_key'],
                        'part_type_full_slug' => $missing['part_type_full_slug'], 'reason' => 'partial_absence_ignored',
                        'action' => 'unchanged', 'vehicles' => [$missing['vehicle'] ?? []]];
                }
            }
            unset($missing);
            $result['full_scope']['archives'] = [];
            $result['full_scope']['partial'] = true;
            $result['execution_counts']['archive'] = 0;
            $result['execution_counts']['archive_presence_updates'] = 0;
            $result['execution_counts']['preserved'] = count($result['full_scope']['preserve']);
            $result['execution_allowed'] = $result['snapshot_products'] !== [];
            $result['excel_complete'] = false;
            unset($result['full_scope']['hash']);
            $result['full_scope']['hash'] = hash('sha256', json_encode([$result['full_scope'], $result['execution_products']], JSON_THROW_ON_ERROR));
        }
        if (! hash_equals($result['file']['sha256'], (string) hash_file('sha256', $xlsxPath))) {
            throw new RuntimeException('Excel изменился во время расчёта полного импорта.');
        }

        return $result;
    }
}
