<?php

use App\Models\ImportRun;
use App\Services\Import\CatalogImportApprovedIdentities;
use App\Services\Import\CatalogImportIdentity;
use App\Services\Import\ImportRowProcessor;
use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Import\CatalogImportIdentityBeforeOptimization;
use Tests\Support\IdentityArrayCastImportRun;
use Tests\Support\IdentityCountingImportRun;
use Tests\Support\IsolatedCatalogMySql;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    if (DB::getDriverName() === 'mysql') {
        IsolatedCatalogMySql::assert(app()->environment(), DB::connection()->getConfig());
    } else {
        expect(DB::getDriverName())->toBe('sqlite')->and(DB::connection()->getDatabaseName())->toBe(':memory:');
    }
});

afterEach(fn () => Json::decodeUsing(null));

/** 975 groups, 991 candidates, 49 makes; deliberate duplicates in the first group. */
function identityPerformanceCatalog(): void
{
    $makes = $models = $generations = [];
    for ($make = 1; $make <= 49; $make++) {
        $makes[] = ['id' => $make, 'title' => 'Brand '.$make, 'slug' => 'brand-'.$make, 'norm_key' => 'brand-'.$make, 'is_active' => true];
        for ($model = 1; $model <= ($make === 49 ? 15 : 20); $model++) {
            $id = count($models) + 1;
            $models[] = ['id' => $id, 'vehicle_make_id' => $make, 'title' => 'Model '.$model,
                'slug' => 'model-'.$model, 'norm_key' => 'model-'.$model, 'is_active' => true];
            $generations[] = ['id' => $id, 'vehicle_model_id' => $id, 'title' => '1', 'years_label' => '2000-2005',
                'body' => 'Sedan', 'norm_key' => 'historical-'.$id, 'slug' => 'historical-'.$id,
                'import_source' => 'catalog', 'is_active' => true];
        }
    }
    for ($i = 976; $i <= 991; $i++) {
        $generations[] = array_replace($generations[0], ['id' => $i, 'norm_key' => 'historical-'.$i, 'slug' => 'historical-'.$i]);
    }
    foreach (['vehicle_makes' => $makes, 'vehicle_models' => $models, 'vehicle_generations' => $generations] as $table => $rows) {
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }
}

function identityPerformanceRow(string $make = 'Brand 2', string $model = 'Unknown', string $generation = 'New', string $years = '1970-1971', string $body = 'Sedan', string $restyling = ''): array
{
    return ['', $make, $model, $generation, $years, $body, '_catalog_v2' => true, '_restyling' => $restyling];
}

function identityPerformanceRun(array $baseline = ['generation_id_ceiling' => 991]): ImportRun
{
    return (new ImportRun)->forceFill(['id' => 100, 'type' => 'catalog', 'import_mode' => 'full',
        'prepared_rows' => ['full_scope' => ['identity_baseline' => $baseline]]]);
}

test('make index preserves every result and candidate order of the original resolver', function (): void {
    identityPerformanceCatalog();
    $versioned = (array) DB::table('vehicle_generations')->where('id', 41)->first();
    DB::table('vehicle_generations')->where('id', 41)->update(['restyling' => 'before']);
    DB::table('vehicle_generations')->insert(array_replace($versioned, ['id' => 992, 'slug' => 'after-992', 'norm_key' => 'after-992', 'restyling' => 'after']));
    $before = new CatalogImportIdentityBeforeOptimization(app(CatalogImportApprovedIdentities::class));
    $after = app(CatalogImportIdentity::class);
    $run = identityPerformanceRun();
    $cases = [
        identityPerformanceRow(),
        identityPerformanceRow('New brand', 'Model 1', '1', '2000-2005'),
        identityPerformanceRow('Brand 1', 'Model 1', '1', '2000-2005'),
        identityPerformanceRow('Brand 2', 'Model 1', '1', '2000-2005'),
        identityPerformanceRow('Brand 2', 'Model 1', '2', '2000-2005'),
        identityPerformanceRow('Brand 1', 'Renamed', '1', '2000-2005'),
        identityPerformanceRow('Brand 2', 'Renamed', '1', '2000-2005'),
        identityPerformanceRow('Brand 2', 'Model 1', 'Changed', '2003-2008'),
        identityPerformanceRow('Brand 2', 'Model 1', 'Changed', '2010-2015'),
        identityPerformanceRow('Brand 2', 'Model 1', '1', '2000-2005', 'Sedan', 'before'),
        identityPerformanceRow('Brand 2', 'Model 1', '1', '2000-2005', 'Sedan', 'before / after'),
        identityPerformanceRow('Brand 3', 'Model 1', '1', '2000-2005', 'Sedan', 'before'),
        identityPerformanceRow('Brand 3', 'Model 1', '1', '2000-2005', 'Sedan', 'after'),
        identityPerformanceRow('Brand 3', 'Model 1', '1', '2000-2005'),
    ];
    foreach ([null, $run] as $context) {
        foreach ($cases as $row) {
            expect($after->vehicle($row, $context))->toBe($before->vehicle($row, $context));
            expect($after->resolve($row, 'test-part', 'catalog', $context))->toBe($before->resolve($row, 'test-part', 'catalog', $context));
        }
    }
    expect($after->vehicle($cases[2], $run)['code'])->toBe('ambiguous_vehicle')
        ->and($after->vehicle($cases[4], $run)['code'])->toBe('generation_change')
        ->and($after->vehicle($cases[7], $run)['code'])->toBe('unproven_vehicle_change');
});

test('historical scanning is bounded by the incoming make and prepared rows decode once', function (): void {
    identityPerformanceCatalog();
    $run = (new IdentityCountingImportRun)->forceFill(identityPerformanceRun()->getAttributes());
    $decodes = 0;
    Json::decodeUsing(function ($value, $associative) use (&$decodes) {
        $decodes++;

        return json_decode($value, $associative);
    });
    $identity = app(CatalogImportIdentity::class);
    for ($i = 0; $i < 30; $i++) {
        $identity->vehicle(identityPerformanceRow(model: 'Unknown '.$i), $run);
    }
    expect($decodes)->toBe(1)->and($run->historicalChecks)->toBe(30 * (20 + 3));
    $run->historicalChecks = 0;
    for ($i = 0; $i < 30; $i++) {
        $identity->vehicle(identityPerformanceRow('Absent make', 'Unknown '.$i), $run);
    }
    expect($decodes)->toBe(1)->and($run->historicalChecks)->toBe(30 * 3);
});

test('prepared array cache invalidates on assignment raw hydration refresh and separate run instances', function (): void {
    $run = ImportRun::factory()->create(['prepared_rows' => ['snapshot_version' => 1, 'full_scope' => ['identity_baseline' => ['generation_id_ceiling' => 10]]]]);
    $other = ImportRun::factory()->create(['prepared_rows' => ['full_scope' => ['identity_baseline' => ['generation_id_ceiling' => 20]]]]);
    $decodes = 0;
    Json::decodeUsing(function ($value, $associative) use (&$decodes) {
        $decodes++;

        return json_decode($value, $associative);
    });
    for ($i = 0; $i < 100; $i++) {
        expect($run->prepared_rows['snapshot_version'])->toBe(1);
    }
    expect($decodes)->toBe(1);
    $copy = $run->fresh();
    expect($copy->prepared_rows['snapshot_version'])->toBe(1);
    $data = $run->prepared_rows;
    $data['snapshot_version'] = 2;
    $run->prepared_rows = $data;
    expect($run->prepared_rows['snapshot_version'])->toBe(2)->and($other->prepared_rows['full_scope']['identity_baseline']['generation_id_ceiling'])->toBe(20);
    $detached = $run->prepared_rows;
    $detached['snapshot_version'] = 9;
    expect($run->prepared_rows['snapshot_version'])->toBe(2);
    $run->save();
    // MySQL normalizes JSON object key order; values and list semantics stay unchanged.
    expect($run->fresh()->prepared_rows)->toEqualCanonicalizing($run->prepared_rows)->and($run->isDirty('prepared_rows'))->toBeFalse();
    expect($copy->prepared_rows['snapshot_version'])->toBe(1);
    $copy->refresh();
    expect($copy->prepared_rows['snapshot_version'])->toBe(2);
    DB::table('import_runs')->where('id', $run->id)->update(['prepared_rows' => json_encode(['snapshot_version' => 3])]);
    $run->refresh();
    expect($run->prepared_rows)->toBe(['snapshot_version' => 3]);
    $raw = $run->getAttributes();
    $raw['prepared_rows'] = json_encode(['snapshot_version' => 4]);
    $run->setRawAttributes($raw);
    expect($run->prepared_rows)->toBe(['snapshot_version' => 4]);
    $run->setAttribute('prepared_rows->snapshot_version', 5);
    expect($run->prepared_rows)->toBe(['snapshot_version' => 5]);
    $run->prepared_rows = null;
    expect($run->prepared_rows)->toBeNull()->and($run->toArray()['prepared_rows'])->toBeNull();
});

test('baseline ceiling preserves current FULL exclusions competing writers and context changes', function (): void {
    identityPerformanceCatalog();
    $template = (array) DB::table('vehicle_generations')->where('id', 975)->first();
    foreach ([[1001, 970, 'Current', 100, 'catalog'], [1002, 971, 'Competitor', 200, 'catalog'], [1003, 972, 'Foreign', 100, 'other']] as [$id, $model, $title, $owner, $source]) {
        DB::table('vehicle_generations')->insert(array_replace($template, ['id' => $id, 'vehicle_model_id' => $model,
            'title' => $title, 'years_label' => '2020-2025', 'body' => 'Coupe', 'slug' => 'new-'.$id, 'norm_key' => 'new-'.$id,
            'last_import_run_id' => $owner, 'import_source' => $source]));
    }
    DB::table('vehicle_generations')->where('id', 975)->update(['last_import_run_id' => 100]);
    $identity = app(CatalogImportIdentity::class);
    $before = new CatalogImportIdentityBeforeOptimization(app(CatalogImportApprovedIdentities::class));
    $run = identityPerformanceRun();
    $other = identityPerformanceRun()->forceFill(['id' => 200]);
    $rows = [identityPerformanceRow('Brand 49', 'Model 10', 'Current', '2020-2025', 'Coupe'),
        identityPerformanceRow('Brand 49', 'Model 11', 'Competitor', '2020-2025', 'Coupe'),
        identityPerformanceRow('Brand 49', 'Model 12', 'Foreign', '2020-2025', 'Coupe'),
        identityPerformanceRow('Brand 49', 'Model 15', '1', '2000-2005')];
    foreach ([$run, $other] as $context) {
        foreach ($rows as $row) {
            expect($identity->vehicle($row, $context))->toBe($before->vehicle($row, $context));
        }
    }
    expect($identity->vehicle($rows[0], $run)['generation_id'])->toBeNull()
        ->and($identity->vehicle($rows[0], $other)['generation_id'])->toBe(1001)
        ->and($identity->vehicle($rows[1], $run)['generation_id'])->toBe(1002)
        ->and($identity->vehicle($rows[1], $other)['generation_id'])->toBeNull()
        ->and($identity->vehicle($rows[2], $run)['generation_id'])->toBe(1003)
        ->and($identity->vehicle($rows[3], $run)['generation_id'])->toBe(975);
    $run->prepared_rows = ['full_scope' => ['identity_baseline' => ['generation_id_ceiling' => 1001]]];
    expect($identity->vehicle($rows[0], $run)['generation_id'])->toBe(1001);
    $run->prepared_rows = ['full_scope' => ['identity_baseline' => ['generation_id_ceiling' => 991]]];
    $run->type = 'other';
    expect($identity->vehicle($rows[0], $run)['generation_id'])->toBe(1001);
    $run->type = 'catalog';
    $run->import_mode = 'partial';
    expect($identity->vehicle($rows[0], $run)['generation_id'])->toBe(1001);
    $run->import_mode = 'full';
    foreach ([null, '991', false] as $ceiling) {
        $run->prepared_rows = ['full_scope' => ['identity_baseline' => ['generation_id_ceiling' => $ceiling]]];
        expect($identity->vehicle($rows[0], $run)['generation_id'])->toBe(1001);
    }
    $run->prepared_rows = ['full_scope' => ['identity_baseline' => ['generation_id_ceiling' => 991]]];
    DB::table('vehicle_generations')->where('id', 1001)->update(['last_import_run_id' => 200]);
    $identity->loadExisting();
    expect($identity->vehicle($rows[0], $run)['generation_id'])->toBe(1001);
});

test('a 3523959 byte prepared plan decodes once and matches the old resolver under load', function (): void {
    identityPerformanceCatalog();
    $data = ['full_scope' => ['identity_baseline' => ['generation_id_ceiling' => 991],
        'rows' => array_fill(0, 12000, ['key' => 'catalog:make:model:generation:part', 'product_id' => null,
            'binding' => null, 'review_fingerprint' => str_repeat('a', 64), 'source_rows' => [1, 2]])], 'padding' => ''];
    $data['padding'] = str_repeat('x', 3523959 - strlen(json_encode($data)));
    $raw = json_encode($data);
    expect(strlen($raw))->toBe(3523959);
    unset($data);
    $attributes = identityPerformanceRun()->getAttributes();
    $attributes['prepared_rows'] = $raw;
    $beforeRun = (new IdentityArrayCastImportRun)->setRawAttributes($attributes, true);
    $afterRun = (new ImportRun)->setRawAttributes($attributes, true);
    $reads = [];
    foreach (['before' => $beforeRun, 'after' => $afterRun] as $label => $run) {
        $decodes = 0;
        Json::decodeUsing(function ($value, $associative) use (&$decodes) {
            $decodes++;

            return json_decode($value, $associative);
        });
        $start = hrtime(true);
        for ($i = 0; $i < 100; $i++) {
            $ceiling = $run->prepared_rows['full_scope']['identity_baseline']['generation_id_ceiling'];
        }
        $reads[$label] = ['milliseconds' => (hrtime(true) - $start) / 1e6, 'decodes' => $decodes];
        expect($ceiling)->toBe(991);
    }
    expect($reads['before']['decodes'])->toBe(100)->and($reads['after']['decodes'])->toBe(1);
    unset($beforeRun, $afterRun, $run);
    $profiles = [];
    foreach (['before' => CatalogImportIdentityBeforeOptimization::class, 'decode_cache_only' => CatalogImportIdentityBeforeOptimization::class,
        'identity_changes_only' => CatalogImportIdentity::class, 'after' => CatalogImportIdentity::class] as $label => $class) {
        $identity = new $class(app(CatalogImportApprovedIdentities::class));
        $identity->loadExisting(); // Keep the known inexpensive database load out of row timings.
        $runClass = in_array($label, ['before', 'identity_changes_only'], true) ? IdentityArrayCastImportRun::class : ImportRun::class;
        $run = (new $runClass)->setRawAttributes($attributes, true);
        $decodes = 0;
        Json::decodeUsing(function ($value, $associative) use (&$decodes) {
            $decodes++;

            return json_decode($value, $associative);
        });
        $memoryStart = memory_get_usage();
        $start = hrtime(true);
        $result = $identity->vehicle(identityPerformanceRow(), $run);
        $profiles[$label] = ['milliseconds' => (hrtime(true) - $start) / 1e6, 'decodes' => $decodes, 'retained_bytes' => memory_get_usage() - $memoryStart, 'result' => $result];
        unset($identity, $run);
    }
    expect($profiles['after']['result'])->toBe($profiles['before']['result'])
        ->and($profiles['before']['decodes'])->toBe(1958)->and($profiles['after']['decodes'])->toBe(1)
        ->and($profiles['identity_changes_only']['decodes'])->toBe(2)->and($profiles['decode_cache_only']['decodes'])->toBe(1);
    foreach ($profiles as &$profile) {
        expect($profile['result'])->toBe($profiles['before']['result']);
        $profile['result_hash'] = hash('sha256', json_encode($profile['result']));
    }
    unset($profile);
    $profiles['before']['result_hash'] = hash('sha256', json_encode($profiles['before']['result']));
    $profiles['after']['result_hash'] = hash('sha256', json_encode($profiles['after']['result']));
    foreach ($profiles as &$profile) {
        unset($profile['result']);
    }
    unset($profile);
    fwrite(STDOUT, "\nIDENTITY_PROFILE ".json_encode(['driver' => DB::getDriverName(), 'bytes' => strlen($raw),
        'groups' => 975, 'candidates' => 991, 'makes' => 49, 'reads_100' => $reads, 'new_row' => $profiles])."\n");
});

test('row scope checks reuse the same decoded plan instead of decoding for every row', function (): void {
    $run = identityPerformanceRun();
    $processor = app(ImportRowProcessor::class);
    $decodes = 0;
    Json::decodeUsing(function ($value, $associative) use (&$decodes) {
        $decodes++;

        return json_decode($value, $associative);
    });
    for ($i = 0; $i < 100; $i++) {
        $processor->process($run, identityPerformanceRow(), [], $i + 3);
    }
    expect($decodes)->toBe(1)->and(DB::table('products')->count())->toBe(0)->and(DB::table('vehicle_generations')->count())->toBe(0);
});

test('sealed approved identity context stays independent for each run and updated baseline', function (): void {
    $approved = app(CatalogImportApprovedIdentities::class);
    $run = identityPerformanceRun(['approved_vw_active' => false]);
    $other = identityPerformanceRun(['approved_vw_active' => true])->forceFill(['id' => 200]);
    $decodes = 0;
    Json::decodeUsing(function ($value, $associative) use (&$decodes) {
        $decodes++;

        return json_decode($value, $associative);
    });
    for ($i = 0; $i < 100; $i++) {
        expect($approved->active($run))->toBeFalse()->and($approved->active($other))->toBeTrue();
    }
    expect($decodes)->toBe(2);
    $run->prepared_rows = ['full_scope' => ['identity_baseline' => ['approved_vw_active' => true]]];
    expect($approved->active($run))->toBeTrue()->and($decodes)->toBe(3);
});
