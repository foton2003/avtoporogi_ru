<?php

namespace App\Services\Catalog;

use App\Enums\AdminPermission;
use App\Enums\ImportRunStatus;
use App\Models\CatalogConfiguration;
use App\Models\ImportRun;
use App\Models\PartType;
use App\Models\ProductOptionGroup;
use App\Models\User;
use App\Services\Import\CatalogImportConfigurationPlan;
use App\Services\Import\CatalogImportProductPlan;
use App\Services\Import\CatalogImportStartPreparation;
use App\Services\Import\CatalogImportTiming;
use App\Services\Import\CatalogImportVariantPlan;
use App\Services\Import\CatalogSafePartialImport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Reviewed CSV is authoritative for every current managed price, regardless of historical mode. */
final class CatalogConfigurationInstallation
{
    public function preview(array $rows, array $excludedTypes = []): array
    {
        $desired = [];
        foreach ($rows as $row) {
            $paths = CatalogConfigurationSource::targetPaths($row);
            foreach ($paths as $path) {
                $desired[$path.':'.$row['signature']] = $row;
            }
        }
        $current = app(CatalogConfigurations::class)->ready()
            ? CatalogConfiguration::with('partType', 'template')->whereHas('template',
                fn ($q) => $q->where('slug', 'like', 'matrix_%'))->orderBy('id')->get()
            : collect();
        // Include every previously installed matrix template, including types
        // that disappeared from this CSV. Only matrix templates are eligible for retirement.
        $report = ['added' => [], 'retired' => [], 'reactivated' => [], 'price_conflicts' => []];
        foreach ($current as $row) {
            if (in_array($row->partType->full_slug, $excludedTypes, true)) {
                continue;
            }
            $key = $row->partType->full_slug.':'.$row->signature;
            $source = $desired[$key] ?? null;
            if (! $source) {
                if ($row->is_active) {
                    $report['retired'][] = ['id' => $row->id, 'type' => $row->partType->full_slug, 'label' => $row->label()];
                }

                continue;
            }
            if (! $row->is_active) {
                $report['reactivated'][] = ['id' => $row->id, 'type' => $row->partType->full_slug, 'label' => $row->label()];
            }
            if ($row->price !== $source['price']) {
                $report['price_conflicts'][] = ['id' => $row->id, 'type' => $row->partType->full_slug, 'label' => $row->label(), 'previous_price' => $row->price, 'csv_price' => $source['price']];
            }
            unset($desired[$key]);
        }
        foreach ($desired as $key => $row) {
            $report['added'][] = ['key' => $key, 'options' => $row['options'], 'price' => $row['price']];
        }
        $report['requires_confirmation'] = $report['retired'] !== [] || $report['reactivated'] !== [] || $report['price_conflicts'] !== []
            || ($current->isNotEmpty() && $report['added'] !== []);
        $report['confirmation'] = hash('sha256', json_encode([$rows, $current->map(fn ($row) => $row->only(['id', 'part_type_id', 'product_option_template_id', 'signature', 'options', 'price', 'is_active', 'position', 'updated_at']))->values()->all()], JSON_THROW_ON_ERROR));

        return $report;
    }

    /** Read-only CSV review, bound to one run and the uploaded file's exact bytes. */
    public function previewImport(ImportRun $run, ?array $vehicleDecisions = null, ?callable $progress = null): array
    {
        $missingGroups = array_diff(['profile', 'position', 'material', 'thickness'],
            ProductOptionGroup::pluck('code')->all());
        if (! PartType::whereNull('deleted_at')->exists() || $missingGroups !== []) {
            $this->reject('Не подготовлены обязательные справочники типов деталей и характеристик. Подготовьте справочники отдельно и повторите предпросмотр.');
        }
        if ($run->import_mode === 'safe_partial') {
            $review = app(CatalogSafePartialImport::class)->preview($run, $vehicleDecisions);
            $review['matrix_confirmation'] = $review['confirmation'];
            $review['confirmation'] = $review['safe_confirmation'];

            return $review;
        }
        $vehicleDecisions ??= $run->configuration_review['vehicle_decisions'] ?? [];
        $path = $this->csvPath($run);
        $expected = $run->usesPairedPlan() ? $run->configuration_hash : $run->file_hash;
        $hash = is_file($path) ? hash_file('sha256', $path) : false;
        if (! is_string($hash) || ! is_string($expected) || ! hash_equals($expected, $hash)) {
            $this->reject('CSV изменился или недоступен. Загрузите исходный файл заново.');
        }
        $excluded = [];
        $full = null;
        $progress?->__invoke(15, 'Проверка автомобилей, применимости и ассортимента');
        if ($run->usesPairedPlan()) {
            $full = app(CatalogImportProductPlan::class)->full(Storage::disk('local')->path($run->stored_path), $run->type, csvPath: $path, vehicleDecisions: $vehicleDecisions, archiveMissing: $run->import_mode === 'full');
            $excluded = $full['blocked_types'];
            $rows = $this->scopedRows($path, $excluded);
        } else {
            $rows = app(CatalogConfigurationSource::class)->read($path);
        }
        if (! hash_equals($hash, (string) hash_file('sha256', $path))) {
            $this->reject('CSV изменился во время чтения.');
        }

        return $this->bindReview($run, $this->preview($rows, $excluded), $hash, $vehicleDecisions, $full, $progress);
    }

    /** Only an explicit authorized administrator action may persist consent. */
    public function confirmImport(ImportRun $run, User $user, string $reviewToken, array $vehicleDecisions = [], ?callable $afterConfirmation = null): ImportRun
    {
        if ($run->import_mode === 'safe_partial') {
            return app(CatalogSafePartialImport::class)->confirm($run, $user, $reviewToken, $vehicleDecisions);
        }
        abort_unless($user->canPerformAdminAction(AdminPermission::ManageCatalogImports), 403);

        // Snapshot under the same catalogue guard used by writers, then calculate without a long write transaction.
        $preparation = app(CatalogImportStartPreparation::class);
        $baseline = DB::transaction(function () use ($preparation): string {
            app(CatalogPriceGuard::class)->assertWritable();

            return $preparation->fingerprint();
        });
        $run->refresh();
        $binding = $run->only(['type', 'import_mode', 'stored_path', 'file_hash', 'configuration_path', 'configuration_hash', 'configuration_review']);
        $review = CatalogImportTiming::measure('confirmation.review', fn () => $this->previewImport($run, $vehicleDecisions), ['run_id' => $run->id]);

        return DB::transaction(function () use ($run, $user, $reviewToken, $vehicleDecisions, $review, $preparation, $baseline, $binding, $afterConfirmation): ImportRun {
            app(CatalogPriceGuard::class)->assertWritable();
            $locked = ImportRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== ImportRunStatus::Ready || $locked->initialized_at !== null) {
                $this->reject('Подтвердить можно только ещё не запущенный импорт.');
            }
            $preparation->assertFresh($baseline);
            if ($locked->only(array_keys($binding)) !== $binding) {
                $this->reject('Параметры подтверждения изменились во время расчёта.');
            }
            foreach ([[$locked->stored_path, $locked->file_hash], [$locked->configuration_path, $locked->configuration_hash]] as [$path, $hash]) {
                if ($path === null) {
                    continue;
                }
                $file = Storage::disk('local')->path($path);
                if (! is_file($file) || ! hash_equals((string) $hash, (string) hash_file('sha256', $file))) {
                    $this->reject('Файлы изменились во время подтверждения.');
                }
            }
            if ($locked->usesPairedPlan() && (! ($review['execution_allowed'] ?? false) || ! ($review['schema_ready'] ?? false))) {
                $this->reject('Полный импорт заблокирован проверкой источников или схемы защиты.');
            }
            $this->assertVehicleDecisions($review, $vehicleDecisions);
            if (! hash_equals($review['confirmation'], $reviewToken)) {
                $this->reject('Предпросмотр устарел. Рассчитайте изменения CSV заново и подтвердите их.');
            }
            $locked->forceFill([
                'configuration_review' => $review,
                'configuration_confirmed_hash' => $review['csv_sha256'],
                'configuration_confirmed_by' => $user->id,
                'configuration_confirmed_at' => now(),
            ])->save();
            $afterConfirmation?->__invoke($locked);

            return $locked;
        });
    }

    /** Verification never creates or replaces consent, including for an initially empty matrix. */
    public function assertImportConfirmation(ImportRun $run, array $currentReview): string
    {
        if ($run->import_mode === 'safe_partial') {
            return app(CatalogSafePartialImport::class)->assertPreview($run, $currentReview);
        }
        $approved = $run->configuration_review;
        if (! $run->configuration_confirmed_at || ! $run->configuration_confirmed_by || ! is_array($approved)
            || ! is_string($run->configuration_confirmed_hash)) {
            $this->reject('Нет подтверждения администратора для CSV этого импорта.');
        }
        if ($run->usesPairedPlan() && (! ($currentReview['execution_allowed'] ?? false) || ! ($currentReview['schema_ready'] ?? false))) {
            $this->reject('Полный импорт заблокирован проверкой источников или схемы защиты.');
        }
        $this->assertVehicleDecisions($currentReview, $approved['vehicle_decisions'] ?? []);
        if (! is_string($approved['confirmation'] ?? null) || ! is_string($approved['matrix_confirmation'] ?? null)
            || ! hash_equals($run->configuration_confirmed_hash, $currentReview['csv_sha256'])
            || ! hash_equals($approved['confirmation'], $currentReview['confirmation'])) {
            $this->reject('Подтверждённый предпросмотр устарел или CSV изменился. Требуется новое подтверждение.');
        }

        return $approved['matrix_confirmation'];
    }

    public function csvPath(ImportRun $run): string
    {
        if (! $run->usesPairedPlan() && $run->import_mode !== 'csv') {
            $this->reject('Для этого режима подтверждение CSV не применяется.');
        }
        $path = $run->usesPairedPlan() ? $run->configuration_path : $run->stored_path;
        if (! is_string($path) || $path === '') {
            $this->reject('Для импорта не загружен CSV конфигураций.');
        }

        return Storage::disk('local')->path($path);
    }

    public function bindReview(ImportRun $run, array $review, string $csvHash, ?array $vehicleDecisions = null, ?array $full = null, ?callable $progress = null): array
    {
        $vehicleDecisions ??= $run->configuration_review['vehicle_decisions'] ?? [];
        ksort($vehicleDecisions);
        $review['vehicle_decisions'] = $vehicleDecisions;
        if ($run->usesPairedPlan()) {
            $xlsx = Storage::disk('local')->path($run->stored_path);
            if (! is_file($xlsx) || ! hash_equals((string) $run->file_hash, (string) hash_file('sha256', $xlsx))) {
                $this->reject('Excel изменился после загрузки.');
            }
            $full ??= app(CatalogImportProductPlan::class)->full($xlsx, $run->type, csvPath: $this->csvPath($run), vehicleDecisions: $vehicleDecisions, archiveMissing: $run->import_mode === 'full');
            $progress?->__invoke(55, 'Проверка защиты общей матрицы');
            $isolation = app(CatalogImportProtections::class)->installation($this->scopedRows($this->csvPath($run), $full['blocked_types']), array_keys(array_filter($full['full_scope']['preserve'], fn ($reason) => $reason !== 'partial_absence_ignored')), $full['blocked_types']);
            $configuration = app(CatalogImportConfigurationPlan::class)->plan($full, $this->csvPath($run));
            $progress?->__invoke(70, 'Расчёт вариантов и цен');
            $variants = app(CatalogImportVariantPlan::class)->plan($this->csvPath($run), 'full', $full);
            $review['configuration_valid'] = $configuration['valid'];
            $review['configuration_errors'] = $configuration['diagnostics']['errors'];
            $review['variant_valid'] = $variants['valid'];
            $review['variant_counts'] = $variants['counts'];
            $review['variant_diagnostics'] = $variants['diagnostics'];
            $review['assortment_hash'] = $full['full_scope']['hash'];
            $review['assortment_counts'] = $full['execution_counts'];
            $review['structural_counts'] = $full['structural_counts'];
            $review['mode'] = $run->import_mode === 'full' ? 'full' : 'partial';
            $review['execution_allowed'] = $full['execution_allowed'] && $configuration['execution_allowed'] && $variants['valid'] && $isolation['blocked_types'] === [];
            $review['installation'] = $isolation;
            $review['excluded_types'] = $full['blocked_types'];
            $protectedIds = array_flip(app(CatalogImportProtections::class)->ids());
            $needsArchiveGuard = array_intersect_key($full['full_scope']['archives'], $protectedIds) !== [];
            $review['schema_ready'] = Schema::hasColumns('products', ['import_title_override', 'import_price_override'])
                && Schema::hasColumn('product_variants', 'import_price_override')
                && (! $needsArchiveGuard || app(CatalogImportDatabaseGuards::class)->fullArchiveReady());
            $review['excel_complete'] = $full['excel_complete'];
            $review['new_vehicle_identities'] = $full['new_vehicle_identities'];
            $review['errors'] = [...$full['diagnostics']['errors'], ...$full['exceptions'],
                ...$configuration['diagnostics']['errors'], ...$variants['diagnostics']['errors']];
            $review['preserved_products'] = $full['full_scope']['preserve'];
            $review['preserved_details'] = $full['preserved_details'];
            $review['exception_counts'] = array_count_values(array_column($full['exceptions'], 'code'));
        }
        $review['matrix_confirmation'] = $review['confirmation'];
        $review['run_id'] = $run->id;
        $review['csv_sha256'] = $csvHash;
        $binding = [
            $run->id, $run->import_mode, $run->type, $run->stored_path, $run->file_hash,
            $run->configuration_path, $run->configuration_hash, $csvHash, $review['matrix_confirmation'],
        ];
        if ($full !== null) {
            $binding[] = $full['full_scope']['hash'];
            $binding[] = [$review['variant_counts'], $review['variant_valid'], $review['configuration_valid']];
        }
        $review['confirmation'] = hash('sha256', json_encode($binding, JSON_THROW_ON_ERROR));

        return $review;
    }

    public function assertVehicleDecisions(array $review, array $decisions): void
    {
        $keys = array_column($review['new_vehicle_identities'] ?? [], 'key');
        if (array_diff(array_keys($decisions), $keys) !== []) {
            $this->reject('Решения относятся к устаревшим или неизвестным автомобильным идентичностям.');
        }
        foreach ($keys as $key) {
            if (! in_array($decisions[$key] ?? null, ['approve', 'skip'], true)) {
                $this->reject('Для каждого нового автомобиля отдельно выберите «Создать» или «Пропустить»: '.$key);
            }
        }
    }

    public function scopedRows(string $path, array $excludedTypes): array
    {
        $rows = app(CatalogConfigurationSource::class)->inspect($path)['rows'];
        foreach ($rows as &$row) {
            $row['target_paths'] = array_values(array_diff(CatalogConfigurationSource::targetPaths($row), $excludedTypes));
        }
        unset($row);

        return array_values(array_filter($rows, fn ($r) => $r['target_paths'] !== []));
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['configurationReview' => $message]);
    }
}
