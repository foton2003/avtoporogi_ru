<?php

use App\Enums\ImportRunStatus;
use App\Filament\Pages\CatalogImportPage;
use App\Jobs\CatalogImportPreviewJob;
use App\Jobs\CatalogImportStartJob;
use App\Models\CatalogImportPreview;
use App\Models\ImportRun;
use App\Models\PartType;
use App\Models\Product;
use App\Models\User;
use App\Models\VehicleGeneration;
use App\Models\VehicleMake;
use App\Models\VehicleModel;
use App\Services\Catalog\CatalogConfigurationInstallation;
use App\Services\Catalog\CatalogConfigurations;
use App\Services\Import\CatalogImportPreviewService;
use App\Services\Import\CatalogImportProductPlan;
use Database\Seeders\ProductCatalogSeeder;
use Database\Seeders\ProductOptionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\IsolatedCatalogMySql;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    if (DB::getDriverName() === 'mysql') {
        IsolatedCatalogMySql::assert(app()->environment(), DB::connection()->getConfig());
    }
    Storage::fake('local');
    Storage::fake('public');
    Queue::fake();
    $this->seed([ProductCatalogSeeder::class, ProductOptionSeeder::class]);
    $this->actingAs($this->admin = User::factory()->superAdmin()->create());
});

function asyncPreviewFixture(int $vehicles = 1): array
{
    $type = PartType::factory()->create(['title' => 'Async module', 'parent_id' => null]);
    $csv = Storage::disk('local')->path('async-prices.csv');
    file_put_contents($csv, "Название,Профиль,Положение,Материал,Толщина металла,Цена\nAsync module,-,Левый,ХКС,1 мм,125\n");
    app(CatalogConfigurations::class)->install($csv);
    $xlsx = Storage::disk('local')->path('async-catalog.xlsx');
    $writer = new Writer;
    $writer->openToFile($xlsx);
    $writer->addRow(Row::fromValues(['', '', '', '', '', '', 'Async module']));
    $writer->addRow(Row::fromValues(['Фото', 'Марка', 'Модель', 'Поколение', 'Годы', 'Кузов', 'Async module']));
    for ($i = 0; $i < $vehicles; $i++) {
        $writer->addRow(Row::fromValues(['', 'Async make', 'Model '.$i, 'First', '2001-2005', 'Body', 1]));
    }
    $writer->close();
    $run = ImportRun::factory()->create(['type' => 'catalog', 'import_mode' => 'full', 'status' => ImportRunStatus::Ready,
        'stored_path' => basename($xlsx), 'file_hash' => hash_file('sha256', $xlsx),
        'configuration_path' => basename($csv), 'configuration_hash' => hash_file('sha256', $csv)]);

    return compact('run', 'xlsx', 'csv', 'type');
}

function prepareAsyncPreview(ImportRun $run): CatalogImportPreview
{
    $p = app(CatalogImportPreviewService::class)->request($run);
    app()->call([new CatalogImportPreviewJob($p->id, $p->revision), 'handle']);

    return $p->fresh();
}

function asyncCatalogFingerprint(): string
{
    $state = [];
    foreach (['products', 'product_variants', 'product_images', 'product_fitments', 'vehicle_makes', 'vehicle_models',
        'vehicle_generations', 'part_types', 'catalog_configurations', 'catalog_import_protections'] as $table) {
        $state[$table] = DB::table($table)->orderBy($table === 'catalog_import_protections' ? 'product_id' : 'id')->get()->toArray();
    }

    return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
}

test('upload returns without calculating a plan and repeated uploads register only one durable preparation', function (): void {
    $f = asyncPreviewFixture();
    ImportRun::whereKey($f['run']->id)->delete();
    $this->app->bind(CatalogImportProductPlan::class, fn () => throw new LogicException('A HTTP request must never resolve the heavy planner.'));
    $before = asyncCatalogFingerprint();
    $upload = fn () => Livewire::test(CatalogImportPage::class)->set('importMode', 'full')
        ->set('file', UploadedFile::fake()->createWithContent('base.xlsx', file_get_contents($f['xlsx'])))
        ->set('configurationFile', UploadedFile::fake()->createWithContent('prices.csv', file_get_contents($f['csv'])))
        ->call('submitImport')->assertHasNoErrors()->assertSee('Ожидание очереди');
    $start = hrtime(true);
    $page = $upload();
    $seconds = (hrtime(true) - $start) / 1e9;
    $upload();
    $run = ImportRun::firstOrFail();
    expect(ImportRun::count())->toBe(1)->and(CatalogImportPreview::count())->toBe(1)
        ->and($run->started_at)->toBeNull()->and($run->processed_rows)->toBe(0)
        ->and(asyncCatalogFingerprint())->toBe($before)->and($seconds)->toBeLessThan(5.0);
    Queue::assertPushed(CatalogImportPreviewJob::class, 1);
    expect(strlen(json_encode($page->get('configurationReview'))))->toBeLessThan(5000);
});

test('the background result survives reload and polling reads only bounded pages without recomputing', function (): void {
    $f = asyncPreviewFixture(31);
    $before = asyncCatalogFingerprint();
    $p = prepareAsyncPreview($f['run']);
    expect($p->state)->toBe('ready')->and($p->summary['detail_counts']['new_vehicle_identities'])->toBe(31)
        ->and($p->summary['pending_vehicles'])->toBe(31)->and(asyncCatalogFingerprint())->toBe($before);
    $this->app->bind(CatalogImportProductPlan::class, fn () => throw new LogicException('A HTTP request must never resolve the heavy planner.'));
    $page = Livewire::withQueryParams(['preview' => $f['run']->id])->test(CatalogImportPage::class)
        ->call('refreshPreview')->call('previewConfigurationImport', $f['run']->id)->assertHasNoErrors();
    expect($page->get('configurationReview'))->not->toHaveKeys(['errors', 'new_vehicle_identities', 'preserved_details'])
        ->and(strlen(json_encode($page->get('configurationReview'))))->toBeLessThan(8000)
        ->and(app(CatalogImportPreviewService::class)->rows($f['run']->id, 'new_vehicle_identities'))->toHaveCount(25)
        ->and(app(CatalogImportPreviewService::class)->rows($f['run']->id, 'new_vehicle_identities', 2))->toHaveCount(6);
    expect($page->instance()->activeRun()->getAttributes())->not->toHaveKeys(['configuration_review', 'prepared_rows', 'detail_columns']);
    Queue::assertPushed(CatalogImportPreviewJob::class, 1);
});

test('file tampering records a preparation failure without changing the catalogue and retry replaces that failed revision', function (): void {
    $f = asyncPreviewFixture();
    $bytes = file_get_contents($f['csv']);
    $p = app(CatalogImportPreviewService::class)->request($f['run']);
    $before = asyncCatalogFingerprint();
    file_put_contents($f['csv'], 'tampered');
    expect(fn () => app()->call([new CatalogImportPreviewJob($p->id, $p->revision), 'handle']))->toThrow(ValidationException::class);
    expect($p->fresh()->state)->toBe('failed')->and($p->fresh()->error)->toContain('изменился')
        ->and(asyncCatalogFingerprint())->toBe($before)->and($f['run']->fresh()->started_at)->toBeNull();
    file_put_contents($f['csv'], $bytes);
    $next = prepareAsyncPreview($f['run']);
    expect($next->revision)->toBe(2)->and($next->state)->toBe('ready');
});

test('duplicate jobs and a live lease cannot calculate or publish the same revision twice', function (): void {
    $f = asyncPreviewFixture();
    $p = app(CatalogImportPreviewService::class)->request($f['run']);
    $p->update(['state' => 'running', 'lease' => (string) Str::uuid(), 'lease_until' => now()->addMinutes(5)]);
    app()->call([new CatalogImportPreviewJob($p->id, $p->revision), 'handle']);
    expect($p->fresh()->attempts)->toBe(0);
    $p->update(['lease_until' => now()->subSecond()]);
    app()->call([new CatalogImportPreviewJob($p->id, $p->revision), 'handle']);
    expect($p->fresh()->state)->toBe('ready')->and($p->fresh()->attempts)->toBe(1);
    $hash = $p->fresh()->report_hash;
    app()->call([new CatalogImportPreviewJob($p->id, $p->revision), 'handle']);
    expect($p->fresh()->report_hash)->toBe($hash)->and($p->fresh()->attempts)->toBe(1);
});

test('confirmation is queued only for a completed individually reviewed plan and rejects stale catalogue evidence before starting', function (): void {
    $f = asyncPreviewFixture();
    $service = app(CatalogImportPreviewService::class);
    $p = prepareAsyncPreview($f['run']);
    expect(fn () => $service->confirm($f['run'], $this->admin, $p->summary['confirmation']))->toThrow(ValidationException::class);
    $identity = $service->rows($f['run']->id, 'new_vehicle_identities')[0];
    $service->saveDecisions($f['run'], [$identity['key'] => 'approve']);
    expect(fn () => $service->confirm($f['run'], $this->admin, $p->summary['confirmation']))->toThrow(ValidationException::class);
    $p = $service->request($f['run'], true);
    app()->call([new CatalogImportPreviewJob($p->id, $p->revision), 'handle']);
    $p->refresh();
    $service->confirm($f['run'], $this->admin, $p->summary['confirmation']);
    $service->confirm($f['run'], $this->admin, $p->summary['confirmation']);
    expect($f['run']->fresh()->started_at)->toBeNull();
    Queue::assertPushed(CatalogImportPreviewJob::class, fn ($job) => $job->confirmation);
    $f['type']->update(['title' => 'Changed tree']);
    $before = asyncCatalogFingerprint();
    expect(fn () => app()->call([new CatalogImportPreviewJob($p->id, $p->revision, true), 'handle']))->toThrow(ValidationException::class);
    expect($f['run']->fresh()->started_at)->toBeNull()->and($f['run']->fresh()->configuration_confirmed_at)->toBeNull()
        ->and(asyncCatalogFingerprint())->toBe($before);
    Queue::assertNotPushed(CatalogImportStartJob::class);
});

test('explicit confirmation starts exactly once after a fresh background check', function (): void {
    $f = asyncPreviewFixture();
    $service = app(CatalogImportPreviewService::class);
    $p = prepareAsyncPreview($f['run']);
    $identity = $service->rows($f['run']->id, 'new_vehicle_identities')[0];
    $service->saveDecisions($f['run'], [$identity['key'] => 'approve']);
    $p = $service->request($f['run'], true);
    app()->call([new CatalogImportPreviewJob($p->id, $p->revision), 'handle']);
    $service->confirm($f['run'], $this->admin, $p->fresh()->summary['confirmation']);
    app()->call([new CatalogImportPreviewJob($p->id, $p->revision, true), 'handle']);
    app()->call([new CatalogImportPreviewJob($p->id, $p->revision, true), 'handle']);
    expect($p->fresh()->state)->toBe('confirmed')->and($f['run']->fresh()->status)->toBe(ImportRunStatus::RunningRows)
        ->and($f['run']->fresh()->configuration_confirmed_by)->toBe($this->admin->id)->and(Product::count())->toBe(0);
    Queue::assertPushed(CatalogImportStartJob::class, 1);
});

test('the supplied real Excel and CSV upload stays bounded and never resolves the heavy planner in HTTP', function (): void {
    $excel = getenv('DVASHOP_ASYNC_BENCH_EXCEL');
    $csv = getenv('DVASHOP_ASYNC_BENCH_CSV');
    if (! $excel || ! $csv) {
        $this->markTestSkipped('Supply the actual paired sources for the upload timing check.');
    }
    $hashes = [hash_file('sha256', $excel), hash_file('sha256', $csv)];
    $this->app->bind(CatalogImportProductPlan::class, fn () => throw new LogicException('Heavy HTTP calculation detected.'));
    $page = Livewire::test(CatalogImportPage::class)
        ->set('file', UploadedFile::fake()->createWithContent('base_auto.xlsx', file_get_contents($excel)))
        ->set('configurationFile', UploadedFile::fake()->createWithContent('conf_price.csv', file_get_contents($csv)));
    $start = hrtime(true);
    $page->call('submitImport')->assertHasNoErrors()->assertSee('Ожидание очереди');
    $seconds = (hrtime(true) - $start) / 1e9;
    expect($seconds)->toBeLessThan(5.0)->and(ImportRun::count())->toBe(1)
        ->and([hash_file('sha256', $excel), hash_file('sha256', $csv)])->toBe($hashes);
    Queue::assertPushed(CatalogImportPreviewJob::class, 1);
    file_put_contents('/tmp/dvashop-async-real-upload-'.DB::getDriverName().'.json', json_encode(['driver' => DB::getDriverName(), 'seconds' => $seconds,
        'summary_bytes' => strlen(json_encode($page->get('configurationReview'))), 'source_sha256' => $hashes]));
});

test('a transient preparation error retries the same revision and an exhausted old delivery cannot fail a newer revision', function (): void {
    $f = asyncPreviewFixture();
    $real = app(CatalogImportProductPlan::class);
    $attempt = 0;
    $this->app->bind(CatalogImportProductPlan::class, function () use ($real, &$attempt) {
        if (++$attempt === 1) {
            throw new RuntimeException('Transient calculation failure');
        }

        return $real;
    });
    $p = app(CatalogImportPreviewService::class)->request($f['run']);
    $job = new CatalogImportPreviewJob($p->id, $p->revision);
    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'Transient');
    expect($p->fresh()->state)->toBe('queued')->and($p->fresh()->error)->toContain('Transient')
        ->and($f['run']->fresh()->started_at)->toBeNull();
    app()->call([$job, 'handle']);
    expect($p->fresh()->state)->toBe('ready')->and($p->fresh()->attempts)->toBe(2);
    $next = app(CatalogImportPreviewService::class)->request($f['run'], true);
    $job->failed(new RuntimeException('Old delivery exhausted'));
    expect($next->fresh()->state)->toBe('queued')->and($next->fresh()->error)->toBeNull();
    $newJob = new CatalogImportPreviewJob($next->id, $next->revision);
    $newJob->failed(new RuntimeException('Worker exhausted'));
    expect($next->fresh()->state)->toBe('failed')->and($next->fresh()->error)->toContain('exhausted');
    $next->update(['decisions' => ['obsolete_identity' => 'approve']]);
    $retry = app(CatalogImportPreviewService::class)->request($f['run'], true);
    app()->call([new CatalogImportPreviewJob($retry->id, $retry->revision), 'handle']);
    expect($retry->fresh()->state)->toBe('ready')->and($retry->fresh()->decisions)->toBe([])
        ->and($retry->fresh()->summary['pending_vehicles'])->toBe(1);
});

test('one preparation resolves the FULL product planner once and exports errors without a Livewire payload', function (): void {
    $f = asyncPreviewFixture();
    $real = app(CatalogImportProductPlan::class);
    $calls = 0;
    $this->app->bind(CatalogImportProductPlan::class, function () use ($real, &$calls) {
        $calls++;

        return $real;
    });
    $p = prepareAsyncPreview($f['run']);
    expect($calls)->toBe(1)->and(is_file(Storage::disk('local')->path($p->errors_path)))->toBeTrue();
    $page = Livewire::withQueryParams(['preview' => $f['run']->id])->test(CatalogImportPage::class)
        ->call('downloadPreviewErrors')->assertFileDownloaded('import-'.$f['run']->id.'-preview-errors.csv');
    expect($calls)->toBe(1)->and($page->get('configurationReview'))->not->toHaveKey('errors');
});

test('bulk consent covers over two thousand identities preserves skips and queues one bounded recalculation', function (): void {
    $f = asyncPreviewFixture(2001);
    $service = app(CatalogImportPreviewService::class);
    $p = prepareAsyncPreview($f['run']);
    $key = $service->rows($f['run']->id, 'new_vehicle_identities')[0]['key'];
    $service->saveDecisions($f['run'], [$key => 'skip']);
    $before = asyncCatalogFingerprint();
    Queue::fake();
    $start = hrtime(true);
    $next = $service->approvePendingVehicles($f['run'], $this->admin, $p->id, $p->revision, $p->summary['confirmation']);
    $service->approvePendingVehicles($f['run'], $this->admin, $p->id, $p->revision, $p->summary['confirmation']);
    $bulkSeconds = (hrtime(true) - $start) / 1e9;
    expect($next->decisions)->toHaveCount(2001)
        ->and($next->decisions[$key])->toBe('skip')
        ->and(array_count_values($next->decisions)['approve'])->toBe(2000)
        ->and($next->revision)->toBe($p->revision + 1)
        ->and($bulkSeconds)->toBeLessThan(5)
        ->and(asyncCatalogFingerprint())->toBe($before);
    Queue::assertPushed(CatalogImportPreviewJob::class, 1);
    app()->call([new CatalogImportPreviewJob($next->id, $next->revision), 'handle']);
    $ready = $next->fresh();
    expect($ready->summary['pending_vehicles'])->toBe(0)
        ->and($ready->summary['approved_vehicles'])->toBe(2000)
        ->and($ready->summary['skipped_vehicles'])->toBe(1);
    $page = Livewire::withQueryParams(['preview' => $f['run']->id])->test(CatalogImportPage::class);
    $snapshotBytes = strlen(json_encode($page->snapshot));
    expect($snapshotBytes)->toBeLessThan(50000)
        ->and(count($page->get('newVehicleDecisions')))->toBeLessThanOrEqual(25)
        ->and(strlen(json_encode($page->get('configurationReview'))))->toBeLessThan(8000)
        ->and($page->instance()->vehicleDecisionsReady())->toBeTrue();
    $service->approvePendingVehicles($f['run'], $this->admin, $ready->id, $ready->revision, $ready->summary['confirmation']);
    Queue::assertPushed(CatalogImportPreviewJob::class, 1);
    fwrite(STDOUT, sprintf("\nBulk %s: %.4f s, Livewire snapshot %d bytes\n", DB::getDriverName(), $bulkSeconds, $snapshotBytes));
});

test('bulk consent rejects stale evidence and unauthorized users atomically', function (string $change): void {
    $f = asyncPreviewFixture();
    $service = app(CatalogImportPreviewService::class);
    $p = prepareAsyncPreview($f['run']);
    $user = $this->admin;
    $revision = $p->revision;
    $token = $p->summary['confirmation'];
    if ($change === 'excel') {
        file_put_contents($f['xlsx'], 'changed', FILE_APPEND);
    }
    if ($change === 'csv') {
        file_put_contents($f['csv'], 'changed', FILE_APPEND);
    }
    if ($change === 'revision') {
        $revision++;
    }
    if ($change === 'token') {
        $token = 'wrong';
    }
    if ($change === 'keys') {
        $p->update(['decisions' => ['foreign' => 'approve']]);
    }
    if ($change === 'started') {
        $f['run']->update(['started_at' => now()]);
    }
    if ($change === 'status') {
        $f['run']->update(['status' => ImportRunStatus::RunningRows]);
    }
    if ($change === 'permission') {
        $user = User::factory()->create();
    }
    if ($change === 'bindings') {
        $p->update(['summary' => array_replace($p->summary, ['type_bindings_fingerprint' => 'old'])]);
    }
    $before = $p->fresh()->decisions;
    Queue::fake();
    try {
        $service->approvePendingVehicles($f['run'], $user, $p->id, $revision, $token);
        $this->fail('Invalid consent accepted');
    } catch (ValidationException|HttpException $e) {
        expect($p->fresh()->decisions)->toBe($before)->and($p->fresh()->state)->toBe('ready');
    }
    Queue::assertNothingPushed();
})->with(['excel', 'csv', 'revision', 'token', 'keys', 'permission', 'bindings', 'started', 'status']);

test('missing mandatory dictionaries stop preparation with one actionable error', function (): void {
    $f = asyncPreviewFixture();
    DB::table('product_option_groups')->where('code', 'profile')->update(['code' => 'missing-profile']);
    expect(fn () => app(CatalogConfigurationInstallation::class)->previewImport($f['run']))
        ->toThrow(ValidationException::class, 'Не подготовлены обязательные справочники');
});

test('bulk consent excludes incomplete invalid and conflicting automobiles from the planner set', function (): void {
    $f = asyncPreviewFixture();
    $make = VehicleMake::factory()->create(['title' => 'Existing make', 'norm_key' => 'existing-make']);
    $model = VehicleModel::factory()->create(['vehicle_make_id' => $make->id, 'title' => 'Existing model', 'norm_key' => 'existing-model']);
    VehicleGeneration::factory()->create(['vehicle_model_id' => $model->id, 'title' => 'First', 'years_label' => '2001-2005', 'body' => 'Body']);
    $writer = new Writer;
    $writer->openToFile($f['xlsx']);
    foreach ([
        ['', '', '', '', '', '', 'Async module'],
        ['Фото', 'Марка', 'Модель', 'Поколение', 'Годы', 'Кузов', 'Async module'],
        ['', 'Valid make', 'Valid model', 'First', '2001-2005', 'Body', 1],
        ['', 'Incomplete make', '', 'First', '2001-2005', 'Body', 1],
        ['', 'Invalid make', 'Invalid model', 'First', '2001-2005', 'Body', 'truue'],
        ['', 'Existing make', 'Existing model', 'Second', '2001-2005', 'Body', 1],
    ] as $row) {
        $writer->addRow(Row::fromValues($row));
    }
    $writer->close();
    $f['run']->update(['file_hash' => hash_file('sha256', $f['xlsx'])]);
    $service = app(CatalogImportPreviewService::class);
    $p = prepareAsyncPreview($f['run']);
    expect($p->summary['pending_vehicles'])->toBe(1)->and($p->summary['problem_records'])->toBeGreaterThan(0);
    $before = asyncCatalogFingerprint();
    $next = $service->approvePendingVehicles($f['run'], $this->admin, $p->id, $p->revision, $p->summary['confirmation']);
    expect($next->decisions)->toHaveCount(1)->and(asyncCatalogFingerprint())->toBe($before);
});

test('Livewire bulk consent keeps page skips and returns before resolving the heavy planner', function (): void {
    $f = asyncPreviewFixture(31);
    $p = prepareAsyncPreview($f['run']);
    $service = app(CatalogImportPreviewService::class);
    $keys = array_column($service->rows($f['run']->id, 'new_vehicle_identities'), 'key');
    $page = Livewire::withQueryParams(['preview' => $f['run']->id])->test(CatalogImportPage::class);
    $service->saveDecisions($f['run'], [$keys[0] => 'skip']);
    $this->app->bind(CatalogImportProductPlan::class, fn () => throw new LogicException('No heavy planner in HTTP'));
    Queue::fake();
    $page->set('newVehicleDecisions', [$keys[0] => 'approve', $keys[1] => 'skip'])
        ->call('approvePendingVehicles', $p->id, $p->revision, $p->summary['confirmation'])
        ->assertHasNoErrors();
    expect($p->fresh()->decisions[$keys[0]])->toBe('skip')
        ->and($p->fresh()->decisions[$keys[1]])->toBe('skip')
        ->and($page->get('newVehicleDecisions'))->toBe([])
        ->and($page->get('configurationReview')['preview_state'])->toBe('queued');
    Queue::assertPushed(CatalogImportPreviewJob::class, 1);
});
