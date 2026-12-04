<?php

use App\Enums\ImportRunStatus;
use App\Models\ImportLog;
use App\Models\ImportRun;
use App\Services\Import\ImportImageDownloader;
use App\Services\Import\ImportImageRecovery;
use App\Services\ImportStatusService;
use App\Services\SpreadsheetReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    // Only the connection's reported name is changed; PDO remains isolated SQLite :memory:.
    expect(app()->environment())->toBe('testing')
        ->and(DB::getDriverName())->toBe('sqlite')
        ->and(DB::connection()->getDatabaseName())->toBe(':memory:');
    DB::connection()->setDatabaseName('dvashop_catalog_stage_20261022');
    config(['queue.default' => 'database', 'queue.failed.driver' => 'database-uuids', 'queue.failed.database' => config('database.default')]);
    Bus::fake();
    Http::preventStrayRequests();
    $this->mock(SpreadsheetReader::class)->shouldNotReceive('catalogImageRows');
    $this->mock(ImportImageDownloader::class)->shouldNotReceive('downloadVehicleGenerationImage', 'downloadProductImage');
    Storage::fake('local');
    $keys = [];
    $logs = [];
    foreach (range(1, 1872) as $id) {
        $key = $id.':'.hash('sha256', 'https://example.test/'.$id.'.jpg');
        $keys[] = $key;
        $logs[] = ['import_run_id' => 1, 'level' => 'info', 'message' => 'Registered result',
            'context' => json_encode(['vehicle_image_result_key' => $key.':initial', 'result' => $id <= 1867 ? 'saved' : 'failed'])];
    }
    $this->run = ImportRun::factory()->create(['id' => 1, 'import_mode' => 'full', 'status' => ImportRunStatus::ProcessingImages,
        'total_rows' => 1958, 'processed_rows' => 1958, 'queued_images' => 1872, 'processed_images' => 1866, 'failed_images' => 5,
        'queued_vehicle_image_keys' => $keys, 'stored_path' => 'missing.xlsx', 'heartbeat_at' => null]);
    foreach (array_chunk($logs, 200) as $chunk) {
        DB::table('import_logs')->insert($chunk);
    }
    $this->recovery = app(ImportImageRecovery::class);
});

afterEach(function (): void {
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
    DB::connection()->setDatabaseName(':memory:');
});

test('production completion preview is read only and apply only reconciles counters and finishes normally', function (): void {
    $other = ImportRun::factory()->create();
    $otherBefore = $other->fresh()->getRawOriginal();
    $before = $this->run->fresh()->getRawOriginal();
    $logsBefore = $this->run->logs()->orderBy('id')->get()->toJson();
    Storage::disk('local')->assertMissing('missing.xlsx');
    $preview = $this->recovery->completeRegisteredProduction(1);
    expect($this->run->fresh()->getRawOriginal())->toBe($before)
        ->and($this->run->logs()->orderBy('id')->get()->toJson())->toBe($logsBefore)
        ->and($preview['after'])->toBe(['processed' => 1867, 'failed' => 5]);
    $this->travel(2)->seconds();
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(update|insert|delete|replace|alter|drop)\b/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });
    $result = $this->recovery->completeRegisteredProduction(1, true, $preview['confirmation']);
    $run = $this->run->fresh();
    expect($result['status'])->toBe('done')->and($run->processed_images)->toBe(1867)
        ->and($run->failed_images)->toBe(5)->and($run->finished_at)->not->toBeNull()
        ->and($other->fresh()->getRawOriginal())->toBe($otherBefore)
        ->and($run->logs()->orderBy('id')->limit(1872)->get()->toJson())->toBe($logsBefore)
        ->and(collect($run->getRawOriginal())->except(['processed_images', 'status', 'finished_at', 'heartbeat_at', 'updated_at'])->all())
        ->toBe(collect($before)->except(['processed_images', 'status', 'finished_at', 'heartbeat_at', 'updated_at'])->all());
    foreach ($writes as $sql) {
        expect($sql)->toMatch('/^(update "import_runs"|insert into "import_logs")/i');
    }
});

test('production completion refuses incomplete ambiguous active or mismatched state without changes', function (string $case): void {
    $preview = $this->recovery->completeRegisteredProduction(1);
    $first = $this->run->logs()->first();
    match ($case) {
        'missing' => $first->delete(),
        'duplicate' => $first->replicate()->save(),
        'unexpected' => ImportLog::create(['import_run_id' => 1, 'level' => 'info', 'message' => 'Unexpected',
            'context' => ['vehicle_image_result_key' => '9999:'.str_repeat('a', 64).':initial', 'result' => 'saved']]),
        'conflicting keys' => $first->update(['context' => $first->context + ['image_task_result_key' => 'product:wrong']]),
        'unknown result' => $first->update(['context' => array_replace($first->context, ['result' => 'unknown'])]),
        'wrong database' => DB::connection()->setDatabaseName('another_database'),
        'rows' => $this->run->update(['processed_rows' => 1957]),
        'mode' => $this->run->update(['import_mode' => 'safe_partial']),
        'status' => $this->run->update(['status' => ImportRunStatus::Paused]),
        'stale confirmation' => $this->run->update(['last_error' => 'changed after preview']),
        'stale journal' => $first->update(['context' => $first->context + ['note' => 'changed after preview']]),
        'queued job' => DB::table('jobs')->insert(['queue' => 'another-queue', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => time() + 3600, 'created_at' => time()]),
        'failed job' => DB::table('failed_jobs')->insert(['uuid' => 'fixture', 'connection' => 'database', 'queue' => 'imports-images', 'payload' => '{}', 'exception' => 'fixture', 'failed_at' => now()]),
        'unknown backend' => config(['queue.default' => 'redis']),
        'unfinished task' => ImportLog::create(['import_run_id' => 1, 'level' => 'info', 'message' => 'Pending journal',
            'context' => ['image_task_key' => 'vehicle:'.$this->run->queued_vehicle_image_keys[0].':initial',
                'image_task' => ['key' => 'vehicle:'.$this->run->queued_vehicle_image_keys[0].':initial', 'kind' => 'vehicle', 'entity_id' => 1,
                    'url' => null, 'retry_of_log_id' => null, 'state' => 'running', 'lease_until' => time() + 600]]]),
    };
    $before = $this->run->fresh()->getRawOriginal();
    $logs = $this->run->logs()->orderBy('id')->get()->toJson();
    expect(fn () => $this->recovery->completeRegisteredProduction(1, true, $preview['confirmation']))->toThrow(RuntimeException::class);
    expect($this->run->fresh()->getRawOriginal())->toBe($before)
        ->and($this->run->logs()->orderBy('id')->get()->toJson())->toBe($logs);
})->with(['missing', 'duplicate', 'unexpected', 'conflicting keys', 'unknown result', 'wrong database', 'rows', 'mode', 'status',
    'stale confirmation', 'stale journal', 'queued job', 'failed job', 'unknown backend', 'unfinished task']);

test('production completion requires confirmation and refuses other runs or a second application', function (): void {
    $preview = $this->recovery->completeRegisteredProduction(1);
    expect(fn () => $this->recovery->completeRegisteredProduction(1, true))->toThrow(RuntimeException::class)
        ->and(fn () => $this->recovery->completeRegisteredProduction(1, true, 'wrong'))->toThrow(RuntimeException::class)
        ->and(fn () => $this->recovery->completeRegisteredProduction(2))->toThrow(RuntimeException::class);
    $this->recovery->completeRegisteredProduction(1, true, $preview['confirmation']);
    $before = $this->run->fresh()->getRawOriginal();
    $logs = $this->run->logs()->count();
    expect(fn () => $this->recovery->completeRegisteredProduction(1, true, $preview['confirmation']))->toThrow(RuntimeException::class);
    expect($this->run->fresh()->getRawOriginal())->toBe($before)->and($this->run->logs()->count())->toBe($logs);
});

test('production CLI retains the generic recovery ban and requires explicit receipt-only confirmation', function (): void {
    app()->instance('env', 'production');
    expect(fn () => $this->artisan('catalog-import:recover-images', ['run' => 1])->run())->toThrow(RuntimeException::class, 'локальной БД');
    // SQLite is deliberately refused in real production, including with the incident flag.
    expect(fn () => $this->recovery->completeRegisteredProduction(1))->toThrow(RuntimeException::class);
    app()->instance('env', 'testing');
    $before = $this->run->fresh()->getRawOriginal();
    $this->artisan('catalog-import:recover-images', ['run' => 1, '--complete-registered-production' => true])->assertSuccessful();
    expect($this->run->fresh()->getRawOriginal())->toBe($before);
    expect(fn () => $this->artisan('catalog-import:recover-images', ['run' => 1, '--complete-registered-production' => true, '--apply' => true])->run())
        ->toThrow(RuntimeException::class, '--confirm');
    $preview = $this->recovery->completeRegisteredProduction(1);
    $this->artisan('catalog-import:recover-images', ['run' => 1, '--complete-registered-production' => true, '--apply' => true,
        '--confirm' => $preview['confirmation']])->assertSuccessful();
});

test('production completion rolls back counters if normal completion fails', function (): void {
    $preview = $this->recovery->completeRegisteredProduction(1);
    $before = $this->run->fresh()->getRawOriginal();
    $logs = $this->run->logs()->count();
    $this->mock(ImportStatusService::class)->shouldReceive('finishImagesIfComplete')->once()
        ->andThrow(new RuntimeException('completion failed'));
    expect(fn () => $this->recovery->completeRegisteredProduction(1, true, $preview['confirmation']))
        ->toThrow(RuntimeException::class, 'completion failed');
    expect($this->run->fresh()->getRawOriginal())->toBe($before)->and($this->run->logs()->count())->toBe($logs);
});
