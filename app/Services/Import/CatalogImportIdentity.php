<?php

namespace App\Services\Import;

use App\Models\ImportRun;
use App\Models\Product;
use App\Models\VehicleGeneration;
use App\Support\CatalogText;
use Illuminate\Database\Eloquent\Collection;
use RuntimeException;

/** One read-only resolver for preview, snapshot preflight and actual row processing. */
final class CatalogImportIdentity
{
    private ?array $existing = null;

    private array $otherMakes = [];

    /** Historical groups indexed by make, then model/years/body; retain group and ID order. */
    private array $otherGenerations = [];

    private ?array $products = null;

    private array $vehicleCache = [];

    private array $materializedCandidates = [];

    public function __construct(private readonly CatalogImportApprovedIdentities $approved, private readonly bool $reviewedMigration = false) {}

    public static function version(string $description): string
    {
        $description = mb_strtolower(CatalogText::plain($description));
        $pre = str_contains($description, 'дорест') || str_contains($description, 'before');
        $post = str_contains(str_replace('дорест', '', $description), 'рест') || str_contains($description, 'after');
        // A shared applicability is one vehicle. Other descriptive labels are metadata.
        if (($pre && $post) || (! $pre && ! $post)) {
            return '';
        }

        return CatalogText::normKey($description, 'restyling');
    }

    public static function structuralKey(string $title, ?string $years, ?string $body): string
    {
        return CatalogText::normKey(trim($title.' '.$years.' '.CatalogImportFormat::body($body ?? '')), 'generation', 120);
    }

    public function vehicle(array $row, ?ImportRun $run = null): array
    {
        $result = $this->unapprovedVehicle($row, $run);
        $entry = ($this->reviewedMigration ? $this->approved->vehicleEntry($row, $run) : null);
        if ($entry === null) {
            return $result;
        }
        try {
            $this->approved->validate($entry, $row, $entry['part_type_path'], 'catalog');
        } catch (RuntimeException $e) {
            return array_replace($result, ['error' => $e->getMessage(), 'code' => 'approved_identity_conflict']);
        }

        return array_replace($result, ['generation' => $entry['vehicle']['historical']['norm_key'],
            'generation_id' => $entry['vehicle_generation_id'], 'error' => null, 'approved_identity' => true]);
    }

    public function isApprovedVehicle(array $row, ?ImportRun $run = null): bool
    {
        return ($this->reviewedMigration ? $this->approved->vehicleEntry($row, $run) : null) !== null;
    }

    /** Return the existing relation before the importer can create a VW make/model. */
    public function approvedGeneration(array $row, ?ImportRun $run = null): ?VehicleGeneration
    {
        if (! $this->isApprovedVehicle($row, $run)) {
            return null;
        }
        $result = $this->vehicle($row, $run);
        if ($result['error'] !== null) {
            throw new RuntimeException($result['error']);
        }

        return VehicleGeneration::findOrFail($result['generation_id']);
    }

    private function unapprovedVehicle(array $row, ?ImportRun $run = null): array
    {
        if ($this->existing === null) {
            $this->loadExisting();
        }
        $baseline = $run?->prepared_rows['full_scope']['identity_baseline'] ?? null;
        $key = json_encode([array_slice($row, 1, 5), $row['_restyling'] ?? '', $run?->id, $run?->type, $run?->import_mode, $run?->configuration_path,
            $baseline], JSON_THROW_ON_ERROR);

        return $this->vehicleCache[$key] ??= $this->calculateVehicle($row, $run, $baseline['generation_id_ceiling'] ?? null);
    }

    private function calculateVehicle(array $row, ?ImportRun $run, mixed $ceiling): array
    {
        if ($this->existing === null) {
            $this->loadExisting();
        }
        $make = CatalogText::normKey($row[1], 'make', 120);
        $model = CatalogText::normKey($row[2], 'model', 120);
        $base = self::structuralKey($row[3], $row[4], $row[5]);
        $version = self::version($row['_restyling'] ?? '');
        $generation = $version === '' ? $base : self::structuralKey($row[3].' restyling '.$version, $row[4], $row[5]);
        $matches = $this->historical($this->existing[$make.':'.$model.':'.$base] ?? [], $run, $ceiling);
        $compatible = array_filter($matches, fn ($v) => $v['version'] === $version);
        // A single historical, unqualified applicability can retain its identity.
        // Competing incoming versions are rejected by the whole-file preflight.
        if ($compatible === [] && $version !== '' && count($matches) === 1 && reset($matches)['version'] === '') {
            $compatible = $matches;
        }
        $result = ['make' => $make, 'model' => $model, 'generation' => $generation, 'proposed_generation' => $generation,
            'generation_id' => null, 'version' => $version, 'error' => null, 'candidate_ids' => []];
        if ($version !== '' && $matches !== [] && $compatible === []
            && ! array_filter($matches, fn ($v) => $v['version'] === '')) {
            // An explicitly different version can be created; it never adopts an old ID.
            return $result;
        }
        if (count($compatible) > 1 || ($matches !== [] && $compatible === [])) {
            return array_replace($result, ['error' => 'Неоднозначные существующие автомобили или применимости: '.$make.':'.$model.':'.$base,
                'code' => 'ambiguous_vehicle', 'candidate_ids' => array_keys($matches)]);
        }
        if ($compatible !== []) {
            $match = reset($compatible);
            $labels = array_map(self::technicalLabel(...), [$row[1], $row[2], $row[3], $row[4], CatalogImportFormat::body($row[5])]);
            if ($labels !== $match['technical_labels']) {
                return array_replace($result, ['error' => 'Совпадение технического ключа не доказывает одинаковое написание автомобиля. Проверьте исходные названия.',
                    'code' => 'unproven_normalized_vehicle_collision', 'candidate_ids' => array_keys($matches)]);
            }
            $ordinal = preg_match('/^\s*(\d+)\b/u', $row[3], $number) ? $number[1] : null;
            $neighbors = $this->historical($this->otherGenerations[$make][$model.':'.self::structuralKey('', $row[4], $row[5])] ?? [], $run, $ceiling);
            $contradictions = array_filter($neighbors, fn ($v) => $ordinal !== null && $v['ordinal'] !== null && $ordinal !== $v['ordinal']);
            if ($contradictions !== []) {
                return array_replace($result, ['error' => 'При тех же марке, модели, годах и кузове в истории указано другое поколение. Требуется проверка исходной строки.',
                    'code' => 'generation_change', 'candidate_ids' => array_keys($neighbors)]);
            }

            return array_replace($result, ['make' => $match['make'], 'model' => $match['model'],
                'generation' => $match['generation'], 'generation_id' => $match['id']]);
        }
        $other = $this->historical($this->otherMakes[$model.':'.$base] ?? [], $run, $ceiling);
        if ($other !== []) {
            return array_replace($result, ['error' => 'Возможное изменение марки или рынка; автоматическое объединение запрещено.',
                'code' => 'make_or_market_change', 'candidate_ids' => array_keys($other)]);
        }
        $near = $this->historical($this->otherGenerations[$make][$model.':'.self::structuralKey('', $row[4], $row[5])] ?? [], $run, $ceiling);
        if ($near !== []) {
            return array_replace($result, ['error' => 'При тех же марке, модели, годах и кузове отличается поколение.',
                'code' => 'generation_change', 'candidate_ids' => array_keys($near)]);
        }

        $alternatives = [];
        foreach ($this->otherGenerations[$make] ?? [] as $candidates) {
            foreach ($this->historical($candidates, $run, $ceiling) as $candidate) {
                if ($candidate['make'] !== $make) {
                    continue;
                }
                $sameDesignation = $candidate['base'] === $base;
                $sameModelBody = $candidate['model'] === $model
                    && $candidate['body'] === CatalogText::normKey(CatalogImportFormat::body($row[5]), 'body', 120);
                preg_match_all('/\d{4}/', $row[4], $years);
                $range = count($years[0]) >= 2 ? [(int) $years[0][0], (int) $years[0][1]] : null;
                $overlap = $sameModelBody && $range && $candidate['range']
                    && max($range[0], $candidate['range'][0]) <= min($range[1], $candidate['range'][1]);
                if ($sameDesignation || $overlap) {
                    $alternatives[$candidate['id']] = true;
                }
            }
        }
        if ($alternatives !== []) {
            return array_replace($result, ['error' => 'Возможное переименование модели или изменение применимости; идентичность не доказана.',
                'code' => 'unproven_vehicle_change', 'candidate_ids' => array_keys($alternatives)]);
        }

        return $result;
    }

    public function resolve(array $row, string $partPath, string $source, ?ImportRun $run = null): array
    {
        // A vehicle-level allowlist hit must never approve an unlisted part.
        $vehicle = $this->unapprovedVehicle($row, $run);
        $newKey = self::fromSegments($source, $vehicle['make'], $vehicle['model'], $vehicle['proposed_generation'], $partPath);
        $stableKey = self::fromSegments($source, $vehicle['make'], $vehicle['model'], $vehicle['generation'], $partPath);
        $result = $vehicle + ['import_key' => $stableKey, 'new_import_key' => $newKey, 'product_id' => null, 'historical_candidates' => []];
        $entry = $this->reviewedMigration ? $this->approved->entry($newKey, $run) : null;
        if ($entry !== null) {
            try {
                $this->approved->validate($entry, $row, $partPath, $source);
            } catch (RuntimeException $e) {
                return array_replace($result, ['error' => $e->getMessage(), 'code' => 'approved_identity_conflict',
                    'historical_candidates' => [['id' => $entry['product_id'], 'import_key' => $entry['import_key']]]]);
            }

            return array_replace($result, ['import_key' => $entry['import_key'], 'product_id' => $entry['product_id'],
                'generation' => $entry['vehicle']['historical']['norm_key'], 'generation_id' => $entry['vehicle_generation_id'],
                'error' => null, 'approved_identity' => true,
                'historical_candidates' => [['id' => $entry['product_id'], 'import_key' => $entry['import_key']]]]);
        }
        if ($vehicle['error'] !== null) {
            $this->loadProducts();
            foreach ($vehicle['candidate_ids'] as $id) {
                foreach ($this->products[$source][$id][$partPath] ?? [] as $product) {
                    $result['historical_candidates'][] = $product;
                }
            }

            return $result;
        }
        try {
            $matches = $this->historicalProducts($vehicle['generation_id'], $partPath, $source);
        } catch (RuntimeException $e) {
            return array_replace($result, ['error' => $e->getMessage(), 'code' => 'foreign_product_binding']);
        }
        $result['historical_candidates'] = $matches;
        if (count($matches) > 1) {
            return array_replace($result, ['error' => 'Несколько исторических товаров соответствуют автомобилю и типу детали.',
                'code' => 'ambiguous_product', 'historical_candidates' => $matches]);
        }
        if ($matches !== []) {
            $product = reset($matches);
            if (! filled($product['import_key'])) {
                return array_replace($result, ['error' => 'У существующего товара нет проверяемого импортного ключа.', 'code' => 'missing_product_key']);
            }
            $result['import_key'] = $product['import_key'];
            $result['product_id'] = $product['id'];
        }

        return $result;
    }

    /**
     * A resolved plan may intentionally have no product/generation ID. Validate its
     * materialized result without turning this FULL's new vehicles into history.
     * Used by both cell application and recovery, after the signed scope is checked.
     */
    public function assertMaterializedProduct(ImportRun $run, array $row, string $partPath, Product $product): void
    {
        $expected = $run->prepared_rows['full_scope']['rows'][$row['_row_number'] ?? 0][$partPath] ?? null;
        $actual = $this->resolve($row, $partPath, $run->type, $run);
        $product->loadMissing('fitments.generation.model.make', 'partType');
        $fitment = $product->fitments->count() === 1 ? $product->fitments->first() : null;
        $g = $fitment?->generation;
        if ($expected === null || $actual['error'] !== null || $actual['import_key'] !== $expected['key']
            || $product->trashed() || $product->import_key !== $expected['key'] || $product->import_source !== $run->type
            || $product->partType?->full_slug !== $partPath || ! $fitment?->is_primary || $fitment->note !== null
            || $g?->model?->make === null) {
            throw new RuntimeException('Идентичность или применимость товара #'.$product->id.' не соответствует подписанному FULL.');
        }
        if ($expected['product_id'] !== null) {
            if ($product->id !== $expected['product_id'] || $actual['product_id'] !== $expected['product_id']
                || $g->id !== $actual['generation_id'] || ! is_string($expected['binding'] ?? null)
                || ! hash_equals($expected['binding'], CatalogImportAssortmentPolicy::binding($product))) {
                throw new RuntimeException('Исходная историческая привязка товара #'.$product->id.' изменилась.');
            }

            return;
        }
        $labels = [$g->model->make->title, $g->model->title, $g->title, $g->years_label, CatalogImportFormat::body($g->body ?? '')];
        $sourceLabels = [$row[1], $row[2], $row[3], $row[4], CatalogImportFormat::body($row[5])];
        if ((string) $product->last_import_run_id !== (string) $run->id
            || array_map(self::technicalLabel(...), $labels) !== array_map(self::technicalLabel(...), $sourceLabels)
            || self::version($g->restyling ?? '') !== self::version($row['_restyling'] ?? '')
            || $g->model->make->norm_key !== $actual['make'] || $g->model->norm_key !== $actual['model']
            || $g->norm_key !== $actual['generation']) {
            throw new RuntimeException('Новый товар #'.$product->id.' связан с другим автомобилем или импортом.');
        }
        if ($actual['generation_id'] !== null) {
            if ($g->id !== $actual['generation_id']) {
                throw new RuntimeException('Подменено подтверждённое поколение товара #'.$product->id.'.');
            }
        } else {
            $ceiling = $run->prepared_rows['full_scope']['identity_baseline']['generation_id_ceiling'] ?? null;
            if (! is_int($ceiling) || $g->id <= $ceiling || $g->import_source !== $run->type
                || (string) $g->last_import_run_id !== (string) $run->id) {
                throw new RuntimeException('Поколение нового товара #'.$product->id.' не принадлежит этому FULL.');
            }
        }
        // Exactly the norm_key OR slug lookup used by ImportRowProcessor::vehicleGeneration.
        // Cache only within a resolver's loaded snapshot, never across loadExisting/runs.
        $candidateKey = json_encode([$run->id, $g->vehicle_model_id, $actual['generation']], JSON_THROW_ON_ERROR);
        $ids = $this->materializedCandidates[$candidateKey] ??= $this->generationCandidates($g->vehicle_model_id, $actual['generation'])->modelKeys();
        if ($ids !== [$g->id] || $this->forGeneration($g, $partPath, $run->type) !== $product->import_key) {
            throw new RuntimeException('Неоднозначная привязка нового товара #'.$product->id.' к поколению.');
        }
    }

    /** One selection rule for actual creation/replay and materialized verification. */
    public function generationCandidates(int $modelId, string $generationKey): Collection
    {
        return VehicleGeneration::query()->where('vehicle_model_id', $modelId)
            ->where(fn ($q) => $q->where('norm_key', $generationKey)->orWhere('slug', $generationKey))
            ->limit(2)->get();
    }

    public function key(array $row, string $partPath, string $source, ?ImportRun $run = null): string
    {
        $result = $this->resolve($row, $partPath, $source, $run);
        if ($result['error'] !== null) {
            throw new RuntimeException($result['error']);
        }

        return $result['import_key'];
    }

    public function forGeneration(VehicleGeneration $generation, string $partPath, string $source): string
    {
        $generation->loadMissing('model.make');
        $matches = $this->historicalProducts($generation->id, $partPath, $source);
        if (count($matches) > 1) {
            throw new RuntimeException('Несколько исторических товаров соответствуют автомобилю и типу детали.');
        }

        return $matches !== [] ? reset($matches)['import_key'] : self::fromSegments($source,
            $generation->model->make->norm_key, $generation->model->norm_key, $generation->norm_key, $partPath);
    }

    private function historicalProducts(?int $generationId, string $path, string $source): array
    {
        if ($generationId === null) {
            return [];
        }
        $this->loadProducts();

        $matches = $this->products[$source][$generationId][$path] ?? [];
        foreach ($this->products as $owner => $generations) {
            if ((string) $owner !== $source && ($generations[$generationId][$path] ?? []) !== []) {
                throw new RuntimeException('Автомобиль и тип уже принадлежат товару другого источника или ручному товару.');
            }
        }

        return array_values($matches);
    }

    /** Keep real history and competing writers; exclude only this FULL's new vehicles. */
    private function historical(array $candidates, ?ImportRun $run, mixed $ceiling): array
    {
        if (! $run?->usesPairedPlan() || ! is_int($ceiling)) {
            return $candidates;
        }

        return array_filter($candidates, fn ($v) => ! ($v['id'] > $ceiling
            && (string) $v['last_import_run_id'] === (string) $run->id
            && $v['import_source'] === $run->type));
    }

    private function loadProducts(): void
    {
        if ($this->products !== null) {
            return;
        }
        $this->products = [];
        Product::withTrashed()
            ->select(['id', 'import_source', 'import_key', 'part_type_id'])
            ->with('fitments:id,product_id,vehicle_generation_id', 'partType:id,full_slug')
            ->chunkById(500, function ($products): void {
                foreach ($products as $product) {
                    foreach ($product->fitments as $fitment) {
                        $this->products[$product->import_source][$fitment->vehicle_generation_id][$product->partType?->full_slug][$product->id] =
                            ['id' => $product->id, 'import_key' => $product->import_key];
                    }
                }
            });
    }

    public function loadExisting(): void
    {
        $this->existing = $this->otherMakes = $this->otherGenerations = [];
        $this->products = null;
        $this->vehicleCache = $this->materializedCandidates = [];
        VehicleGeneration::withTrashed()->with(['model' => fn ($q) => $q->withTrashed()->with(['make' => fn ($q) => $q->withTrashed()])])->chunkById(500, function ($generations): void {
            foreach ($generations as $generation) {
                $model = $generation->model;
                $make = $model?->make;
                if (! $make) {
                    continue;
                }
                $title = preg_replace('/\s*\[[^\]]*\]/u', '', $generation->title);
                $description = $generation->restyling ?: (preg_match('/\[([^\]]*)\]/u', $generation->title, $m) ? $m[1] : '');
                $base = self::structuralKey($title, $generation->years_label, $generation->body);
                $v = ['id' => $generation->id, 'make' => $make->norm_key, 'model' => $model->norm_key,
                    'technical_labels' => array_map(self::technicalLabel(...), [$make->title, $model->title, $title, $generation->years_label, CatalogImportFormat::body($generation->body ?? '')]),
                    'last_import_run_id' => $generation->last_import_run_id, 'import_source' => $generation->import_source,
                    'base' => $base, 'body' => CatalogText::normKey(CatalogImportFormat::body($generation->body ?? ''), 'body', 120),
                    'range' => preg_match_all('/\d{4}/', $generation->years_label ?? '', $years) && count($years[0]) >= 2 ? [(int) $years[0][0], (int) $years[0][1]] : null,
                    'generation' => $generation->norm_key, 'version' => self::version($description),
                    'ordinal' => preg_match('/^\s*(\d+)\b/u', $title, $number) ? $number[1] : null];
                $this->existing[$make->norm_key.':'.$model->norm_key.':'.$base][$generation->id] = $v;
                $titleMake = CatalogText::normKey($make->title, 'make', 120);
                $titleModel = CatalogText::normKey($model->title, 'model', 120);
                $this->existing[$titleMake.':'.$titleModel.':'.$base][$generation->id] = $v;
                $this->otherMakes[$model->norm_key.':'.$base][$generation->id] = $v;
                $this->otherGenerations[$make->norm_key][$model->norm_key.':'.self::structuralKey('', $generation->years_label, $generation->body)][$generation->id] = $v;
            }
        });
    }

    private static function technicalLabel(mixed $value): string
    {
        $value = mb_strtolower(CatalogText::plain($value, 1000));
        $value = preg_replace('/\\p{Pd}/u', '-', $value);

        return preg_replace('/\\s*([()\\/\\-])\\s*/u', '$1', $value);
    }

    public static function fromSegments(string $source, string $make, string $model, string $generation, string $partPath): string
    {
        return CatalogText::stableKey([$source, $make, $model, $generation, ...explode('/', $partPath)], ':', 240, 'catalog');
    }
}
