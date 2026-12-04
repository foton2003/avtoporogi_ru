<?php

namespace App\Services\Import;

use App\Models\Product;
use App\Models\VehicleGeneration;
use App\Services\Catalog\CatalogImportProtections;
use App\Services\SpreadsheetReader;
use App\Support\CatalogText;

/** Evidence for the existing FULL snapshot, not a second importer or identity resolver. */
final class CatalogImportAssortmentPolicy
{
    public function apply(array $plan, string $xlsx, bool $materialized = false, array $blockedTypes = [], array $sourceErrors = [], array $blockedProducts = [], array $vehicleDecisions = [], array $typeAbsenceProofs = []): array
    {
        $reader = app(SpreadsheetReader::class);
        $identity = app(CatalogImportIdentity::class);
        $headers = $reader->readMergedDetailHeaders($xlsx);
        $paths = [];
        foreach ($headers as $column => $header) {
            $paths[app(ImportPartTypeResolver::class)->structuralPath($header)][] = $column;
        }
        $rows = [];
        foreach ($reader->catalogRows($xlsx) as $entry) {
            if ($entry['row'] !== null) {
                $rows[$entry['number']] = $entry['row'] + ['_row_number' => $entry['number']];
            }
        }
        $generations = VehicleGeneration::withTrashed()->with(['model' => fn ($q) => $q->withTrashed()
            ->with(['make' => fn ($q) => $q->withTrashed()])])->get()->keyBy('id');
        $blocked = [];
        $exceptions = $sourceErrors;
        $absenceUnscoped = false;
        $blockedRows = [];
        $raw = $plan['diagnostics']['skipped_rows'] === [] ? [] : $reader->readHeaderRows($xlsx, 100000);
        $columns = CatalogImportFormat::columns($reader->readHeaderRows($xlsx, 2));
        foreach ($plan['diagnostics']['skipped_rows'] as $skip) {
            $pattern = [];
            foreach (['make', 'model'] as $field) {
                $pattern[$field] = $this->canonical($raw[$skip['row']][$columns[$field][0]] ?? '');
            }
            $matches = $generations->filter(fn ($g) => $this->matches($g, $pattern));
            if ($matches->isEmpty()) {
                // Unknown model cannot narrow absence to an invented applicability.
                $pattern['model'] = '';
                $matches = $generations->filter(fn ($g) => $this->matches($g, $pattern));
            }
            $absenceUnscoped = $absenceUnscoped || $matches->isEmpty();
            foreach ($matches as $g) {
                $blocked[$g->id][] = ['code' => 'incomplete_excel_row', 'row' => $skip['row']];
            }
            $exceptions[] = ['code' => 'incomplete_excel_row', 'field' => 'vehicle', 'vehicle' => $pattern,
                'columns' => array_map(fn ($field) => CatalogImportCell::column($columns[$field][0]), ['make', 'model', 'generation', 'years', 'body']),
                'action' => 'Пропустить неполную строку; сохранить затронутую историческую применимость.'] + $skip;
        }
        foreach ($plan['expected_products'] as $expected) {
            if ($expected['state'] !== 'unresolved') {
                continue;
            }
            foreach ($expected['source_rows'] as $number) {
                $r = $identity->resolve($rows[$number], $expected['part_type_full_slug'], $plan['source']);
                $ids = array_filter([...$r['candidate_ids'], $r['generation_id']]);
                // Collisions can mark the *previous* row unresolved with an empty candidate list.
                $v = $identity->vehicle($rows[$number]);
                $ids = array_unique([...$ids, ...$v['candidate_ids'], ...array_filter([$v['generation_id']])]);
                foreach ($ids as $id) {
                    $blocked[$id][] = ['code' => 'conflicting_identity', 'row' => $number];
                }
            }
            $exceptions[] = ['code' => 'unresolved_identity', 'key' => $expected['import_key'], 'rows' => $expected['source_rows']];
        }
        // Invalid applicability belongs to its automobile; independent automobiles remain executable.
        foreach ($rows as $number => $row) {
            foreach ($headers as $column => $header) {
                $value = $row['_details'][$column] ?? null;
                // An empty cell makes no presence/absence claim. Missing historical
                // products are held below by absence_not_explicit, never guessed absent.
                if (CatalogText::plain($value) !== '' && CatalogImportCell::parse($value) === null && ! CatalogImportCell::explicitlyAbsent($value)) {
                    $error = ['code' => 'invalid_applicability', 'row' => $number,
                        'field' => CatalogImportCell::column($column), 'source_value' => $value,
                        'vehicle' => array_combine(['make', 'model', 'generation', 'years', 'body'], array_slice($row, 1, 5)),
                        'part_type_full_slug' => app(ImportPartTypeResolver::class)->structuralPath($header), 'reason' => 'Ожидается отметка 1/0, true/false или корректный список HTTP(S) URL изображений.',
                        'action' => 'Автомобиль и зависимые товары сохранены без изменений.'];
                    $blockedRows[$number] = true;
                    $exceptions[] = $error;
                    $v = $identity->vehicle($row);
                    foreach (array_unique([...$v['candidate_ids'], ...array_filter([$v['generation_id']])]) as $id) {
                        $blocked[$id][] = $error;
                    }
                }
            }
        }
        $vehicleRows = [];
        foreach ($rows as $number => $row) {
            $v = $identity->vehicle($row);
            foreach (array_unique([...$v['candidate_ids'], ...array_filter([$v['generation_id']])]) as $id) {
                if ($v['error'] !== null) {
                    $blocked[$id][] = ['code' => $v['code'] ?? 'conflicting_vehicle', 'row' => $number];
                } else {
                    $vehicleRows[$id][$number] = $row;
                }
            }
        }
        $declinedAbsence = [];
        foreach ($rows as $number => $row) {
            $v = $identity->vehicle($row);
            $key = implode(':', [$v['make'], $v['model'], $v['generation']]);
            if ($v['generation_id'] === null && ($vehicleDecisions[$key] ?? null) === 'skip') {
                foreach ($generations as $generation) {
                    if ($this->matches($generation, ['make' => $this->canonical($row[1]), 'model' => $this->canonical($row[2])])) {
                        $declinedAbsence[$generation->id] = true;
                    }
                }
            }
        }
        $products = Product::withTrashed()->where('import_source', $plan['source'])->with('fitments.generation.model.make', 'partType')->get()->keyBy('id');
        $schemaTypes = app(CatalogImportTypeSchema::class)->types();
        foreach ($plan['expected_products'] as $candidate) {
            $newPath = $candidate['part_type_full_slug'];
            if ($candidate['state'] === 'unresolved' || $candidate['product_id'] !== null || isset($schemaTypes[$newPath]['id'])) {
                continue;
            }
            $v = $identity->vehicle($rows[$candidate['source_rows'][0]]);
            if ($v['generation_id'] === null) {
                continue;
            }
            foreach ($plan['missing_products'] as $missing) {
                $oldPath = $missing['part_type_full_slug'];
                $old = $products->get($missing['product_id']);
                if (isset($typeAbsenceProofs[$oldPath]) && $old?->fitments->contains('vehicle_generation_id', $v['generation_id'])) {
                    $blockedTypes = array_values(array_unique([...$blockedTypes, $oldPath, $newPath]));
                    $exceptions[] = ['code' => 'unproven_part_type_change', 'rows' => $candidate['source_rows'],
                        'part_type_full_slug' => $newPath, 'candidate_part_type_full_slug' => $oldPath,
                        'product_id' => $old->id, 'vehicle' => $candidate['vehicle'], 'field' => 'part_type',
                        'reason' => 'Новый непроверенный тип пришёл вместо исчезнувшего типа того же автомобиля.',
                        'action' => 'Сохранить оба типа и все зависимые товары до подтверждения идентичности типа.'];
                }
            }
        }
        $protected = array_fill_keys(app(CatalogImportProtections::class)->ids(), true);
        $preserve = [];
        $execution = [];
        $snapshot = [];
        $rowScope = [];
        $coverage = [];
        $newVehicles = [];
        foreach ($plan['expected_products'] as $expected) {
            if ($expected['state'] === 'unresolved') {
                continue;
            }
            $typeError = in_array($expected['part_type_full_slug'], $blockedTypes, true);
            $productError = in_array($expected['product_id'], $blockedProducts, true);
            $p = $expected['product_id'] ? $products->get($expected['product_id']) : null;
            $resolution = $identity->resolve($rows[$expected['source_rows'][0]], $expected['part_type_full_slug'], $plan['source']);
            $relationUncertain = $p && ($p->fitments->count() !== 1 || $p->fitments->contains(fn ($f) => filled($f->note)) || $resolution['product_id'] !== $p->id || $resolution['import_key'] !== $p->import_key);
            $v = $identity->vehicle($rows[$expected['source_rows'][0]]);
            $g = $generations->get($v['generation_id']);
            $uncertain = isset($blocked[$v['generation_id']]) || array_intersect($expected['source_rows'], array_keys($blockedRows)) !== [] || ($p && $p->fitments->contains(fn ($f) => isset($blocked[$f->vehicle_generation_id])));
            $held = $p && isset($protected[$p->id]);
            $guards = app(CatalogImportProtections::class);
            $inactive = $g && ($g->trashed() || ! $g->model || $g->model->trashed() || ! $g->model->make || $g->model->make->trashed()
                || (! $g->is_active && $guards->protectsVehicle('generation', $g->id))
                || (! $g->model->is_active && $guards->protectsVehicle('model', $g->model->id))
                || (! $g->model->make->is_active && $guards->protectsVehicle('make', $g->model->make->id)));
            if (! $relationUncertain && ! $uncertain && ! isset($blocked[$v['generation_id']]) && $v['error'] === null) {
                foreach ($expected['source_rows'] as $number) {
                    $coverage[$number][$expected['part_type_full_slug']] = ['key' => $expected['import_key'],
                        'generation_id' => $v['generation_id'], 'executable' => ! $held && ! $inactive];
                }
            }
            $newVehicleKey = implode(':', [$v['make'], $v['model'], $v['generation']]);
            $declined = false;
            if ($v['generation_id'] === null && $v['error'] === null && ! $typeError && ! $productError && ! $uncertain) {
                $newVehicles[$newVehicleKey] ??= ['key' => $newVehicleKey, 'vehicle' => $expected['vehicle'], 'rows' => []];
                $newVehicles[$newVehicleKey]['rows'] = array_values(array_unique([...$newVehicles[$newVehicleKey]['rows'], ...$expected['source_rows']]));
                $newVehicles[$newVehicleKey]['decision'] = $vehicleDecisions[$newVehicleKey] ?? 'pending';
                $declined = ($vehicleDecisions[$newVehicleKey] ?? null) === 'skip';
            }
            if ($declined) {
                $exceptions[] = ['code' => 'new_vehicle_declined', 'vehicle' => $expected['vehicle'], 'rows' => $expected['source_rows'],
                    'part_type_full_slug' => $expected['part_type_full_slug'], 'field' => 'vehicle',
                    'reason' => 'Создание автомобиля отклонено отдельно в предпросмотре.', 'action' => 'Пропустить создание автомобиля и зависимого товара.'];

                continue;
            }
            if ($productError || $typeError || $uncertain || $held || $inactive || $relationUncertain) {
                $reason = $productError ? 'invalid_product_variants' : ($typeError ? 'invalid_type_contract' : ($relationUncertain ? 'historical_relation_requires_decision' : ($uncertain ? 'uncertain_applicability' : ($held ? 'permanent_protection_present' : 'inactive_vehicle_requires_decision'))));
                if ($p) {
                    $preserve[$p->id] = $reason;
                    $snapshot[] = $expected;
                }
                $exceptions[] = ['code' => $reason, 'product_id' => $p?->id, 'key' => $expected['import_key'], 'rows' => $expected['source_rows'],
                    'part_type_full_slug' => $expected['part_type_full_slug'], 'vehicle' => $expected['vehicle'],
                    'field' => $typeError ? 'configuration' : 'vehicle/product',
                    'action' => 'Пропустить товар; сохранить его поля, варианты, цены, изображения и связи.'];

                continue;
            }
            $expected['review_fingerprint'] = null;
            $execution[] = $expected;
            $snapshot[] = $expected;
            foreach ($expected['source_rows'] as $number) {
                $rowScope[$number][$expected['part_type_full_slug']] = ['key' => $expected['import_key'], 'product_id' => $expected['product_id'],
                    'binding' => $p ? self::binding($p) : null, 'review_fingerprint' => $expected['review_fingerprint']];
            }
        }
        $archives = [];
        $productsByKey = $products->keyBy('import_key');
        foreach ($plan['missing_products'] as &$missing) {
            $p = $products->get($missing['product_id']);
            $reason = null;
            $evidence = [];
            if (in_array($p->publication_override, ['draft', 'archived'], true)) {
                $reason = 'manual_publication_hold';
            } elseif (isset($protected[$p->id]) && ! isset($paths[$p->partType?->full_slug ?? ''])) {
                $reason = 'permanent_protection_present';
            } elseif (in_array($p->partType?->full_slug, $blockedTypes, true)) {
                $reason = 'invalid_type_contract';
            } elseif ($absenceUnscoped) {
                $reason = 'unscoped_incomplete_row';
            } elseif ($p->fitments->count() !== 1) {
                $reason = 'missing_or_multiple_fitments';
            } else {
                $gid = $p->fitments->first()->vehicle_generation_id;
                $g = $generations->get($gid);
                if (isset($declinedAbsence[$gid])) {
                    $reason = 'declined_vehicle_does_not_prove_absence';
                } elseif (isset($blocked[$gid])) {
                    $reason = 'uncertain_applicability';
                    $evidence = $blocked[$gid];
                } elseif (! $g || ! $g->model || ! $g->model->make || ! $p->partType) {
                    $reason = 'incomplete_historical_identity';
                } elseif (! isset($paths[$p->partType->full_slug])) {
                    if (isset($typeAbsenceProofs[$p->partType->full_slug])) {
                        $evidence = $typeAbsenceProofs[$p->partType->full_slug] + ['generation_id' => $gid];
                    } else {
                        $reason = 'unmapped_historical_type';
                    }
                } elseif (! isset($vehicleRows[$gid])) {
                    $evidence = ['code' => 'absent_vehicle_in_valid_scope', 'generation_id' => $gid,
                        'checked_paths' => [$p->partType->full_slug]];
                } else {
                    $path = $p->partType->full_slug;
                    if (! isset($paths[$path])) {
                        $reason = 'unmapped_historical_type';
                    } else {
                        $positive = false;
                        $unknown = false;
                        foreach ($vehicleRows[$gid] as $row) {
                            foreach ($paths[$path] as $column) {
                                $value = $row['_details'][$column] ?? null;
                                $positive = $positive || CatalogImportCell::parse($value) !== null;
                                $unknown = $unknown || ! CatalogImportCell::explicitlyAbsent($value);
                            }
                        }
                        if ($positive) {
                            $reason = 'positive_applicability_requires_identity_decision';
                        } elseif ($unknown) {
                            $reason = 'absence_not_explicit';
                        } else {
                            $evidence = ['code' => 'explicit_negative_cells', 'rows' => array_keys($vehicleRows[$gid]),
                                'checked_paths' => [$path], 'generation_id' => $gid];
                        }
                    }
                }
            }
            if ($reason === null && isset($protected[$p->id]) && ($evidence['code'] ?? null) !== 'explicit_negative_cells') {
                $reason = 'permanent_protection_requires_explicit_absence';
            }
            if ($reason !== null) {
                $preserve[$p->id] = $reason;
                $missing['action'] = 'preserve_exception';
                $missing['reason'] = $reason;
                $missing['evidence'] = $evidence;
            } else {
                $missing['absence_proof'] = $evidence;
                if ($p->status->value !== 'archived' || $p->import_present === null || (bool) $p->import_present) {
                    $missing['action'] = 'archive';
                    $archives[$p->id] = ['product_id' => $p->id, 'import_key' => $p->import_key,
                        'status' => $p->status->value, 'import_present' => $p->getRawOriginal('import_present'),
                        'updated_at' => $p->getRawOriginal('updated_at'), 'fingerprint' => self::fingerprint($p), 'evidence' => $evidence];
                } else {
                    $missing['action'] = 'keep_archived';
                }
            }
        }
        unset($missing);
        foreach ($products as $p) {
            if ($p->fitments->contains(fn ($f) => isset($blocked[$f->vehicle_generation_id]))) {
                $preserve[$p->id] ??= 'uncertain_applicability';
            }
        }
        if (array_intersect(array_keys($archives), array_keys($preserve))) {
            throw new \RuntimeException('Архивация пересекается с неопределённой областью.');
        }
        $states = [];
        foreach (array_chunk(array_values(array_filter(array_column($execution, 'product_id'))), 100) as $ids) {
            foreach (Product::withTrashed()->whereKey($ids)->with('variants.optionValues', 'fitments', 'images')->get() as $product) {
                $states[$product->id] = CatalogSafePartialState::product($product);
            }
        }
        foreach ($execution as &$item) {
            $item['review_fingerprint'] = $states[$item['product_id']] ?? null;
            foreach ($item['source_rows'] as $number) {
                $rowScope[$number][$item['part_type_full_slug']]['review_fingerprint'] = $item['review_fingerprint'];
            }
        }
        unset($item);
        $preservedDetails = [];
        foreach ($preserve as $id => $reason) {
            $p = $products->get($id);
            $preservedDetails[] = ['product_id' => $id, 'import_key' => $p->import_key,
                'part_type_full_slug' => $p->partType?->full_slug, 'reason' => $reason, 'action' => 'unchanged',
                'vehicles' => $p->fitments->map(function ($f): array {
                    $g = $f->generation;

                    return ['generation_id' => $f->vehicle_generation_id, 'make' => $g?->model?->make?->title,
                        'model' => $g?->model?->title, 'generation' => $g?->title, 'years' => $g?->years_label, 'body' => $g?->body];
                })->all()];
        }
        $plan['preserved_details'] = $preservedDetails;
        $plan['blocked_types'] = array_values($blockedTypes);
        $plan['execution_products'] = $execution;
        $plan['snapshot_products'] = $snapshot;
        $plan['execution_allowed'] = $snapshot !== [] || $archives !== [];
        $plan['excel_complete'] = $plan['valid'] && $exceptions === [] && $preserve === [];
        $plan['diagnostics']['automatic_archiving_safe'] = $plan['excel_complete'];
        $plan['exceptions'] = $exceptions;
        $plan['new_vehicle_identities'] = array_values($newVehicles);
        $typeEvidence = [];
        $schemaTypes = app(CatalogImportTypeSchema::class)->types();
        foreach (array_keys($paths) as $path) {
            $typeEvidence[$path] = $schemaTypes[$path] ?? null;
        }
        $plan['full_scope'] = ['version' => 1, 'excel_sha256' => $plan['file']['sha256'],
            'type_evidence' => $typeEvidence,
            'identity_baseline' => ['generation_id_ceiling' => (int) ($generations->keys()->max() ?? 0),
                'resolver_version' => 2],
            'rows' => $rowScope, 'archives' => $archives, 'preserve' => $preserve,
            'vehicle_decisions' => $vehicleDecisions, 'type_bindings_fingerprint' => app(CatalogImportTypeSchema::class)->bindingsFingerprint(),
            'blocked_vehicle_ids' => array_values(array_unique([...array_keys($blocked), ...array_keys($declinedAbsence)])), 'absence_unscoped' => $absenceUnscoped,
            'readonly_present' => array_values(array_filter(array_column($snapshot, 'product_id'), fn ($id) => $id && isset($preserve[$id])))];
        $plan['execution_counts'] = ['new' => count(array_filter($execution, fn ($e) => $e['product_id'] === null)),
            'updates' => count(array_filter($execution, fn ($e) => $e['product_id'] !== null)),
            'archive' => count(array_filter($archives, fn ($a) => $a['status'] !== 'archived')),
            'archive_presence_updates' => count($archives), 'preserved' => count($preserve),
            'manual_holds' => $products->filter(fn ($p) => in_array($p->publication_override, ['draft', 'archived'], true))->count()];
        $structuralArchives = array_filter($archives, fn ($a) => ($a['evidence']['code'] ?? null) === 'structural_generic_retired');
        $structuralHolds = array_filter($plan['missing_products'], fn ($m) => ($m['action'] ?? null) === 'preserve_exception');
        $plan['structural_counts'] = ['archive' => count($structuralArchives), 'held' => count($structuralHolds),
            'held_by_reason' => array_count_values(array_column($structuralHolds, 'reason'))];
        $plan['execution_counts']['structural_archive'] = count($structuralArchives);
        $plan['full_scope']['hash'] = hash('sha256', json_encode([$plan['full_scope'], $execution], JSON_THROW_ON_ERROR));

        return $plan;
    }

    public static function binding(Product $product): string
    {
        $product->loadMissing('fitments.generation.model.make');
        $relations = $product->fitments->sortBy('id')->map(function ($fitment): array {
            $g = $fitment->generation;

            return [$fitment->only(['vehicle_generation_id', 'note', 'is_primary']),
                $g?->only(['id', 'vehicle_model_id', 'title', 'norm_key', 'years_label', 'body', 'platform', 'restyling']),
                $g?->model?->only(['id', 'vehicle_make_id', 'title', 'norm_key']),
                $g?->model?->make?->only(['id', 'title', 'norm_key'])];
        })->values()->all();

        return hash('sha256', json_encode([$product->only(['id', 'import_key', 'import_source', 'part_type_id', 'publication_override', 'import_title_override']), $relations], JSON_THROW_ON_ERROR));
    }

    public static function fingerprint(Product $p): string
    {
        $p->loadMissing('fitments');

        return hash('sha256', json_encode([$p->getRawOriginal(), $p->fitments->sortBy('id')->map(fn ($f) => $f->getRawOriginal())->values()->all()], JSON_THROW_ON_ERROR));
    }

    public static function seal(int $runId, array $scope): string
    {
        unset($scope['seal']);
        $sort = function ($value) use (&$sort) {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($sort, $value);
        };

        return hash_hmac('sha256', $runId.':'.json_encode($sort($scope), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), config('app.key'));
    }

    private function canonical(mixed $value): string
    {
        return preg_replace('/\s*([\p{Pd}()\/])\s*/u', '$1', preg_replace('/\p{Pd}/u', '-', mb_strtolower(CatalogText::plain($value, 1000))));
    }

    private function matches(VehicleGeneration $g, array $pattern): bool
    {
        $make = fn ($v) => $this->canonical($v);

        return ($pattern['make'] === '' || $make($pattern['make']) === $make($g->model?->make?->title))
            && ($pattern['model'] === '' || $pattern['model'] === $this->canonical($g->model?->title));
    }
}
