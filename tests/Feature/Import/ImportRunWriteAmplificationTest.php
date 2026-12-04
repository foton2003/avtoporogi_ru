<?php

use App\Enums\ImportRunStatus;
use App\Jobs\CatalogImportChunkJob;
use App\Jobs\CatalogImportStartJob;
use App\Jobs\DownloadProductImageJob;
use App\Jobs\DownloadVehicleGenerationImageJob;
use App\Models\ImportRun;
use App\Services\Catalog\CatalogImportDatabaseGuards;
use App\Services\Import\ImportImageTasks;
use App\Services\Import\ImportRowCommit;
use App\Services\Import\ImportRowProcessor;
use App\Services\Import\ImportRunPayloads;
use App\Services\ImportLogger;
use App\Services\ImportRunReportExporter;
use App\Services\ImportRunStats;
use App\Services\ImportStatusService;
use App\Services\Media\ImportMediaDirectory;
use Database\Seeders\ProductCatalogSeeder;
use Database\Seeders\ProductOptionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\Support\FullStartDatabase;

require_once __DIR__.'/../../Support/FullStartFixture.php';

beforeEach(function (): void {
    FullStartDatabase::prepare();
    Storage::fake('local');
    Storage::fake('public');
    Queue::fake();
});
afterEach(fn () => FullStartDatabase::finish());

test('new large payloads stay off the hot row across status counters and refresh', function (): void {
    $prepared = ['snapshot_version' => 1, 'padding' => str_repeat('x', 5400000)];
    $review = ['padding' => str_repeat('r', 1800000)];
    $run = ImportRun::factory()->create(['prepared_rows' => $prepared]);
    $run->forceFill(['configuration_review' => $review])->save();
    $before = DB::table('import_run_payloads')->where('import_run_id', $run->id)->get()->toJson();
    $sql = [];
    DB::listen(function ($event) use (&$sql): void {
        if (str_starts_with($event->sql, 'update')) {
            $sql[] = $event->sql;
        }
    });
    app(ImportRunStats::class)->incrementMany($run, ['created_products' => 7, 'warnings_count' => 3, 'invalid_column' => 99]);
    $run->forceFill(['heartbeat_at' => now()])->save();
    expect(DB::table('import_runs')->where('id', $run->id)->first()->prepared_rows)->toBeNull()
        ->and(DB::table('import_runs')->where('id', $run->id)->first()->configuration_review)->toBeNull()
        ->and($run->fresh()->prepared_rows)->toBe($prepared)->and($run->fresh()->configuration_review)->toBe($review)
        ->and($run->fresh()->created_products)->toBe(7)->and($run->fresh()->warnings_count)->toBe(3)
        ->and(DB::table('import_run_payloads')->where('import_run_id', $run->id)->get()->toJson())->toBe($before);
    expect(count(array_filter($sql, fn ($s) => str_contains($s, 'created_products'))))->toBe(1);
});

test('legacy migration is verified repeatable reversible and never changes run state', function (): void {
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::RunningRows]);
    $prepared = json_encode(['snapshot_version' => 1, 'padding' => str_repeat('p', 5400000)]);
    $review = json_encode(['vehicle_decisions' => ['existing' => 'approved'], 'padding' => str_repeat('r', 1800000)]);
    DB::table('import_runs')->where('id', $run->id)->update(['prepared_rows' => $prepared, 'configuration_review' => $review]);
    expect($run->fresh()->prepared_rows)->toEqualCanonicalizing(json_decode($prepared, true));
    $this->artisan('catalog-import:payloads', ['run' => $run->id])->assertSuccessful();
    expect(DB::table('import_runs')->where('id', $run->id)->value('prepared_rows'))->not->toBeNull();
    $service = app(ImportRunPayloads::class);
    $service->migrate($run->id);
    $service->migrate($run->id);
    expect($run->fresh()->prepared_rows)->toEqualCanonicalizing(json_decode($prepared, true))
        ->and($run->fresh()->configuration_review)->toEqualCanonicalizing(json_decode($review, true))
        ->and($run->fresh()->status)->toBe(ImportRunStatus::RunningRows);
    $service->migrate($run->id, restore: true);
    $service->migrate($run->id, restore: true);
    expect(DB::table('import_runs')->where('id', $run->id)->value('prepared_rows'))->not->toBeNull();
    Queue::assertNothingPushed();
});

test('payload corruption fails closed without clearing the legacy source', function (): void {
    $run = ImportRun::factory()->create(['prepared_rows' => ['snapshot_version' => 1]]);
    DB::table('import_run_payloads')->where('import_run_id', $run->id)->update(['payload' => '{}']);
    expect(fn () => $run->fresh()->prepared_rows)->toThrow(RuntimeException::class, 'целостность');
});

test('batch inserts logs and increments several counters once and all roll back on failure', function (): void {
    $run = ImportRun::factory()->create();
    $logger = app(ImportLogger::class);
    $stats = app(ImportRunStats::class);
    $updates = $inserts = 0;
    DB::listen(function ($q) use (&$updates, &$inserts): void {
        $updates += preg_match('/^update ["`]?import_runs/', $q->sql);
        $inserts += preg_match('/^insert into ["`]?import_logs/', $q->sql);
    });
    $logger->batch($run, function () use ($run, $logger, $stats): void {
        $stats->incrementMany($run, ['created_products' => 2, 'updated_models' => 1]);
        for ($i = 0; $i < 25; $i++) {
            $logger->warning($run, 'Detailed warning', ['row' => $i + 3]);
        }
        $logger->error($run, 'Detailed error', ['row' => 3]);
    });
    expect($updates)->toBe(1)->and($inserts)->toBe(1)->and($run->fresh()->warnings_count)->toBe(25)
        ->and($run->fresh()->errors_count)->toBe(1)->and($run->fresh()->created_products)->toBe(2)
        ->and($run->logs()->count())->toBe(26);
    try {
        $logger->batch($run, function () use ($run, $logger): void {
            for ($i = 0; $i < 60; $i++) {
                $logger->error($run, 'Uncommitted', ['row' => $i]);
            }
            throw new RuntimeException('worker interrupted');
        });
    } catch (RuntimeException) {
    }
    expect($run->logs()->count())->toBe(26)->and($run->fresh()->errors_count)->toBe(1);
});

test('row receipt prevents duplicated work and logs after crash before progress checkpoint', function (): void {
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::RunningRows, 'total_rows' => 30]);
    $work = function () use ($run): void {
        app(ImportRunStats::class)->increment($run, 'created_products');
        app(ImportLogger::class)->warning($run, 'row detail', ['row' => 3]);
    };
    $service = app(ImportRowCommit::class);
    $service->run($run, 0, 'saved', $work);
    // A new service/worker replays offset 0: checkpoint still 0, durable row receipt already committed.
    app()->forgetScopedInstances();
    app(ImportRowCommit::class)->run($run->fresh(), 0, 'saved', $work);
    expect($run->fresh()->created_products)->toBe(1)->and($run->fresh()->warnings_count)->toBe(1)
        ->and($run->logs()->count())->toBe(1)->and($run->fresh()->current_row)->toBe(0);
    try {
        $service->run($run, 1, 'saved', function () use ($work): void {
            $work();
            throw new RuntimeException('crash inside row');
        });
    } catch (RuntimeException) {
    }
    expect(DB::table('import_row_receipts')->where('import_run_id', $run->id)->count())->toBe(1)
        ->and($run->fresh()->created_products)->toBe(1)->and($run->logs()->count())->toBe(1);
    app(ImportRowCommit::class)->run($run, 1, 'saved', $work);
    expect($run->fresh()->created_products)->toBe(2)->and($run->logs()->count())->toBe(2);
});

test('default image directories are narrow persistent writable paths and root-created paths belong to www-data', function (): void {
    $path = app(ImportMediaDirectory::class)->prepare();
    expect(is_writable($path))->toBeTrue()->and(is_dir($path))->toBeTrue();
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        expect(fileowner($path))->toBe(33)->and(filegroup($path))->toBe(33)
            ->and(fileperms($path) & 0002)->toBe(0);
    }
    $this->artisan('media:prepare-import-directories')->assertSuccessful();
});

test('FULL with 2119 rows retains 839 detailed errors and 1688 warnings and never archives', function (): void {
    $this->seed([ProductCatalogSeeder::class, ProductOptionSeeder::class]);
    $f = startPerformanceFixture(2119);
    app()->call([new CatalogImportStartJob($f['run']->id), 'handle']);
    $run = $f['run']->fresh();
    expect($run->initialized_at)->not->toBeNull();
    $real = app(ImportRowProcessor::class);
    $processor = Mockery::mock(ImportRowProcessor::class);
    $processor->shouldReceive('process')->andReturnUsing(function (ImportRun $run, array $row, array $detailColumns, int $rowNumber) use ($real): void {
        if ($rowNumber < 842) {
            throw new RuntimeException('Synthetic row error '.$rowNumber);
        }
        $real->process($run, $row, $detailColumns, $rowNumber);
        if ($rowNumber < 1686) {
            app(ImportLogger::class)->warning($run, 'Synthetic warning A', ['row' => $rowNumber]);
            app(ImportLogger::class)->warning($run, 'Synthetic warning B', ['row' => $rowNumber]);
        }
    });
    app()->instance(ImportRowProcessor::class, $processor);
    $binlogSize = fn () => array_sum(array_map(fn ($r) => (int) $r->File_size, DB::select('SHOW BINARY LOGS')));
    $binlogBefore = DB::getDriverName() === 'mysql' && DB::selectOne('SELECT @@log_bin enabled')->enabled ? $binlogSize() : null;
    $start = hrtime(true);
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    while ($run->fresh()->status?->isRowsRunning()) {
        app()->call([new CatalogImportChunkJob($run->id), 'handle']);
    }
    $run->refresh();
    expect($run->status)->toBe(ImportRunStatus::Failed)->and($run->errors_count)->toBe(839)
        ->and($run->warnings_count)->toBeGreaterThanOrEqual(1689) // Plus existing startup/archival diagnostics.
        ->and($run->processed_rows)->toBe(2119)->and($run->archived_products)->toBe(0)
        ->and($run->archive_skip_reason)->toBe('row_errors')
        ->and(DB::table('import_row_receipts')->where('import_run_id', $run->id)->count())->toBe(2119)
        ->and($run->logs()->where('level', 'error')->count())->toBe(839)
        ->and($run->logs()->where('message', 'Synthetic warning A')->count())->toBe(844)
        ->and($run->logs()->where('message', 'Synthetic warning B')->count())->toBe(844)
        ->and($run->logs()->where('level', 'warning')->count())->toBe($run->warnings_count);
    expect($queries)->toBeLessThan(250000);
    ob_start();
    app(ImportRunReportExporter::class)->logsCsv($run)->sendContent();
    $export = ob_get_clean();
    $stream = fopen('php://temp', 'w+');
    fwrite($stream, $export);
    rewind($stream);
    fgetcsv($stream, escape: ''); // Header, including BOM.
    $errors = [];
    $warnings = ['Synthetic warning A' => 0, 'Synthetic warning B' => 0];
    while (($record = fgetcsv($stream, escape: '')) !== false) {
        if (($record[1] ?? null) === 'Ошибка') {
            $context = json_decode($record[3], true, flags: JSON_THROW_ON_ERROR);
            $errors[$context['row']] = $context['error'];
        }
        if (isset($warnings[$record[2] ?? ''])) {
            $warnings[$record[2]]++;
        }
    }
    fclose($stream);
    expect(array_keys($errors))->toBe(range(3, 841))
        ->and(array_values($errors))->toBe(array_map(fn ($row) => 'Synthetic row error '.$row, range(3, 841)))
        ->and($warnings)->toBe(['Synthetic warning A' => 844, 'Synthetic warning B' => 844]);
    if ($output = getenv('IMPORT_FULL_METRICS')) {
        file_put_contents($output, json_encode(['rows' => 2119, 'errors' => $run->errors_count, 'warnings' => $run->warnings_count,
            'driver' => DB::getDriverName(), 'binlog_delta_bytes' => $binlogBefore === null ? null : $binlogSize() - $binlogBefore,
            'sql_count' => $queries, 'seconds' => (hrtime(true) - $start) / 1e9, 'peak_bytes' => memory_get_peak_usage(true)], JSON_PRETTY_PRINT));
    }
})->group('full_load');

test('killed real MySQL worker rolls back inside a row and committed receipt survives a second kill', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Requires the separately isolated MySQL test configuration');
    }
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::RunningRows, 'total_rows' => 1]);
    $marker = sys_get_temp_dir().'/dvashop-row-marker-'.bin2hex(random_bytes(8));
    $command = [PHP_BINARY, base_path('tests/Support/ImportRowCrashWorker.php'), DB::connection()->getDatabaseName(), (string) $run->id];
    foreach (['inside', 'after'] as $phase) {
        @unlink($marker);
        $worker = new Process([...$command, $phase, $marker], base_path(), ['APP_ENV' => 'testing', 'IMPORT_WORKER_TRACE' => '1', 'TEST_IMPORT_MYSQL_HOST' => config('database.connections.mysql.host')]);
        $worker->start();
        $deadline = microtime(true) + 15;
        while ($worker->isRunning() && microtime(true) < $deadline) {
            clearstatcache(true, $marker);
            if (is_file($marker)) {
                break;
            }
            usleep(50000);
        }
        clearstatcache(true, $marker);
        expect(is_file($marker))->toBeTrue($worker->getErrorOutput().$worker->getOutput());
        $worker->signal(SIGKILL);
        $worker->wait();
        expect($run->fresh()->created_products)->toBe($phase === 'inside' ? 0 : 1)
            ->and($run->fresh()->warnings_count)->toBe($phase === 'inside' ? 0 : 1)
            ->and($run->logs()->count())->toBe($phase === 'inside' ? 0 : 2)
            ->and($run->fresh()->queued_images)->toBe($phase === 'inside' ? 0 : 1)
            ->and(DB::table('jobs')->where('queue', 'imports-images')->count())->toBe($phase === 'inside' ? 0 : 1)
            ->and(DB::table('products')->where('title', 'durable worker product')->count())->toBe($phase === 'inside' ? 0 : 1);
    }
    $retry = new Process([...$command, 'retry', $marker], base_path(), ['APP_ENV' => 'testing', 'TEST_IMPORT_MYSQL_HOST' => config('database.connections.mysql.host')]);
    $retry->mustRun();
    expect($run->fresh()->created_products)->toBe(1)->and($run->logs()->count())->toBe(2)
        ->and($run->fresh()->queued_images)->toBe(1)
        ->and(DB::table('jobs')->where('queue', 'imports-images')->count())->toBe(1);
});

test('concurrent MySQL image counter deltas cannot overwrite row counters', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Requires the separately isolated MySQL test configuration');
    }
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::RunningRows]);
    $command = [PHP_BINARY, base_path('tests/Support/ImportRowCrashWorker.php'), DB::connection()->getDatabaseName(), (string) $run->id, 'images', '-'];
    $workers = [];
    for ($i = 0; $i < 4; $i++) {
        $worker = new Process($command, base_path(), ['APP_ENV' => 'testing', 'IMPORT_WORKER_TRACE' => '1', 'TEST_IMPORT_MYSQL_HOST' => config('database.connections.mysql.host')]);
        $worker->start();
        $workers[] = $worker;
    }
    app(ImportRowCommit::class)->run($run, 0, 'saved', function () use ($run): void {
        app(ImportRunStats::class)->increment($run, 'created_products');
        app(ImportLogger::class)->warning($run, 'row warning', ['row' => 3]);
    });
    foreach ($workers as $worker) {
        $worker->wait();
        expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput().$worker->getOutput());
    }
    expect($run->fresh()->processed_images)->toBe(200)->and($run->fresh()->warnings_count)->toBe(201)
        ->and($run->fresh()->created_products)->toBe(1);
});

test('explicit null and JSON path updates preserve the cold payload model contract', function (): void {
    $run = ImportRun::factory()->create(['prepared_rows' => ['snapshot_version' => 1, 'keep' => [1, 2]]]);
    $run->setAttribute('prepared_rows->snapshot_version', 2);
    $run->save();
    expect($run->fresh()->prepared_rows)->toBe(['snapshot_version' => 2, 'keep' => [1, 2]]);
    $run->prepared_rows = null;
    expect($run->prepared_rows)->toBeNull();
    $run->save();
    expect($run->fresh()->prepared_rows)->toBeNull()
        ->and(DB::table('import_run_payloads')->where('import_run_id', $run->id)->count())->toBe(0);
});

test('payload migration rollback restores legacy data and can be reapplied without data loss', function (): void {
    $run = ImportRun::factory()->create(['prepared_rows' => ['snapshot_version' => 1]]);
    $migration = require database_path('migrations/2026_11_04_000100_separate_import_run_payloads.php');
    $migration->down();
    $migration->down();
    expect(DB::table('import_runs')->where('id', $run->id)->value('prepared_rows'))->not->toBeNull();
    $migration->up();
    app(ImportRunPayloads::class)->migrate($run->id);
    expect($run->fresh()->prepared_rows)->toBe(['snapshot_version' => 1]);
});

test('failed counter statement rolls back detailed logs and leaves no acknowledged event', function (): void {
    $run = ImportRun::factory()->create();
    DB::listen(function ($q): void {
        if (preg_match('/^update ["`]?import_runs/', $q->sql)) {
            throw new RuntimeException('interrupted counter write');
        }
    });
    expect(fn () => app(ImportLogger::class)->error($run, 'must roll back', ['row' => 3]))->toThrow(RuntimeException::class);
    expect($run->logs()->count())->toBe(0)->and($run->fresh()->errors_count)->toBe(0);
});

test('unsupported legacy JSON is refused without clearing the original field', function (): void {
    $run = ImportRun::factory()->create();
    DB::table('import_runs')->where('id', $run->id)->update(['prepared_rows' => '"not a plan"']);
    expect(fn () => app(ImportRunPayloads::class)->migrate($run->id))->toThrow(RuntimeException::class);
    expect(DB::table('import_runs')->where('id', $run->id)->value('prepared_rows'))->toBe('"not a plan"')
        ->and(DB::table('import_run_payloads')->where('import_run_id', $run->id)->count())->toBe(0);
});

test('summary projections omit cold data and never mistake omitted legacy columns for null', function (): void {
    $run = ImportRun::factory()->create(['prepared_rows' => ['snapshot_version' => 1]]);
    // A legacy writer after code rollback can leave a newer value in the original column.
    DB::table('import_runs')->where('id', $run->id)->update(['prepared_rows' => '{"snapshot_version":2}']);
    $summary = ImportRun::select('id', 'status')->findOrFail($run->id);
    $reads = 0;
    DB::listen(function ($q) use (&$reads): void {
        $reads += str_contains($q->sql, 'import_run_payloads');
    });
    expect($summary->prepared_rows)->toBeNull()->and($reads)->toBe(0);
    expect($run->fresh()->prepared_rows)->toBe(['snapshot_version' => 2]);
});

test('large detailed contexts are split into bounded inserts without dropping their contents', function (): void {
    $run = ImportRun::factory()->create();
    $largest = 0;
    DB::listen(function ($q) use (&$largest): void {
        if (preg_match('/^insert into ["`]?import_logs/', $q->sql)) {
            $largest = max($largest, array_sum(array_map(fn ($v) => is_string($v) ? strlen($v) : 8, $q->bindings)));
        }
    });
    app(ImportLogger::class)->batch($run, function () use ($run): void {
        for ($i = 0; $i < 10; $i++) {
            app(ImportLogger::class)->warning($run, 'large detail', ['row' => $i, 'detail' => str_repeat('x', 200000)]);
        }
    });
    expect($largest)->toBeLessThan(262144)->and($run->fresh()->warnings_count)->toBe(10)
        ->and($run->logs()->count())->toBe(10)
        ->and($run->logs()->get()->map(fn ($log) => strlen($log->context['detail']))->all())->toBe(array_fill(0, 10, 200000));
});

test('raw MySQL payload updates and deletes wait for the locked parent just like legacy JSON', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Requires isolated MySQL row locking');
    }
    $run = ImportRun::factory()->create(['prepared_rows' => ['snapshot_version' => 1]]);
    $c = DB::connection()->getConfig();
    $other = new PDO('mysql:host='.$c['host'].';port='.$c['port'].';dbname='.$c['database'],
        $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $other->exec('SET SESSION innodb_lock_wait_timeout=1');
    DB::beginTransaction();
    try {
        ImportRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
        expect(fn () => $other->exec('UPDATE import_run_payloads SET payload=payload WHERE import_run_id='.$run->id))->toThrow(PDOException::class, 'Lock wait timeout exceeded');
        expect(fn () => $other->exec('DELETE FROM import_run_payloads WHERE import_run_id='.$run->id))->toThrow(PDOException::class, 'Lock wait timeout exceeded');
        expect(fn () => $other->exec('INSERT INTO import_run_payloads (import_run_id,field,payload,sha256) VALUES ('.$run->id.",'configuration_review','{}',SHA2('{}',256))"))
            ->toThrow(PDOException::class, 'Lock wait timeout exceeded');
    } finally {
        DB::rollBack();
    }
    expect($run->fresh()->prepared_rows)->toBe(['snapshot_version' => 1]);
});

test('terminal error or cancellation and its problem log commit together', function (string $operation, string $counter): void {
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::RunningRows]);
    DB::listen(function ($q) use ($counter): void {
        if (preg_match('/^update ["`]?import_runs/', $q->sql) && str_contains($q->sql, $counter)) {
            throw new RuntimeException('interrupted problem counter');
        }
    });
    $status = app(ImportStatusService::class);
    expect(fn () => $operation === 'cancel' ? $status->cancel($run) : $status->fail($run, 'terminal error'))
        ->toThrow(RuntimeException::class);
    expect($run->fresh()->status)->toBe(ImportRunStatus::RunningRows)
        ->and($run->fresh()->errors_count)->toBe(0)->and($run->fresh()->warnings_count)->toBe(0)
        ->and($run->logs()->count())->toBe(0)->and($run->fresh()->last_error)->toBeNull();
})->with([['fail', 'errors_count'], ['cancel', 'warnings_count']]);

test('one failed FULL row commits the terminal archive warning and failure exactly once', function (): void {
    $this->seed([ProductCatalogSeeder::class, ProductOptionSeeder::class]);
    $f = startPerformanceFixture(1);
    app()->call([new CatalogImportStartJob($f['run']->id), 'handle']);
    $processor = Mockery::mock(ImportRowProcessor::class);
    $processor->shouldReceive('process')->andThrow(new RuntimeException('single row failure'));
    app()->instance(ImportRowProcessor::class, $processor);
    app()->call([new CatalogImportChunkJob($f['run']->id), 'handle']);
    $run = $f['run']->fresh();
    expect($run->errors_count)->toBe(1, $run->last_error ?? '')
        ->and($run->status)->toBe(ImportRunStatus::Failed)->and($run->archive_skip_reason)->toBe('row_errors');
    app()->call([new CatalogImportChunkJob($f['run']->id), 'handle']);
    expect($run->fresh()->errors_count)->toBe(1)->and($run->logs()->where('level', 'error')->count())->toBe(1);
});

test('one row registers each image key exactly once and can finish images', function (string $kind): void {
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::RunningRows, 'total_rows' => 1]);
    $tasks = app(ImportImageTasks::class);
    app(ImportRowCommit::class)->run($run, 0, 'saved', function () use ($tasks, $run, $kind): void {
        expect($tasks->enqueue($run, $kind, 123, 'https://example.test/photo.jpg'))->toBeTrue();
        expect($tasks->enqueue($run, $kind, 123, 'https://example.test/photo.jpg'))->toBeFalse();
        expect($run->logs()->whereNotNull('context->image_task')->count())->toBe(1);
    });
    expect($run->fresh()->queued_images)->toBe(1);
    app(ImportStatusService::class)->markRowsDone($run);
    $job = $kind === 'vehicle'
        ? new DownloadVehicleGenerationImageJob(123, 'https://example.test/photo.jpg', $run->id)
        : new DownloadProductImageJob(123, 'https://example.test/photo.jpg', $run->id);
    $tasks->complete($job, $kind, true, []);
    expect($run->fresh()->status)->toBe(ImportRunStatus::Done)
        ->and($run->fresh()->processed_images)->toBe(1)
        ->and($tasks->hasUnfinished($run->fresh()))->toBeFalse();
})->with(['product', 'vehicle']);

test('terminal transitions ignore stale run objects', function (string $method, ImportRunStatus $terminal): void {
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::RunningRows]);
    DB::table('import_runs')->where('id', $run->id)->update(['status' => $terminal->value]);
    app(ImportStatusService::class)->{$method}($run, 'stale failure');
    expect($run->fresh()->status)->toBe($terminal)->and($run->logs()->count())->toBe(0);
})->with(['cancel', 'fail', 'markDone', 'failFromRowErrors'])->with([ImportRunStatus::Done, ImportRunStatus::Failed, ImportRunStatus::Canceled]);

test('MySQL terminal writers wait and respect the winning committed transition', function (string $method, ImportRunStatus $terminal, bool $rowErrorsWinner): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Requires two real MySQL connections.');
    }
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::RunningRows, 'total_rows' => 1, 'errors_count' => $rowErrorsWinner ? 2 : 0]);
    $marker = sys_get_temp_dir().'/dvashop-terminal-'.bin2hex(random_bytes(8));
    DB::beginTransaction();
    $worker = new Process([PHP_BINARY, base_path('tests/Support/ImportRowCrashWorker.php'), DB::connection()->getDatabaseName(), (string) $run->id, 'terminal-'.$method, $marker], base_path(), ['APP_ENV' => 'testing', 'IMPORT_WORKER_TRACE' => '1', 'TEST_IMPORT_MYSQL_HOST' => DB::connection()->getConfig('host')]);
    try {
        ImportRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
        $worker->start();
        $deadline = hrtime(true) + 20_000_000_000;
        do {
            clearstatcache(true, $marker);
            $ready = is_file($marker) ? json_decode(file_get_contents($marker), true) : null;
            if (! $ready) {
                usleep(20000);
            }
        } while (! $ready && hrtime(true) < $deadline && $worker->isRunning());
        // Re-read after polling; use a monotonic deadline so wall-clock adjustments cannot end the barrier early.
        clearstatcache(true, $marker);
        $ready = is_file($marker) ? json_decode(file_get_contents($marker), true) : $ready;
        expect($ready)->not->toBeNull(json_encode([
            'status' => $worker->getStatus(), 'exit_code' => $worker->getExitCode(),
            'stderr' => $worker->getErrorOutput(), 'stdout' => $worker->getOutput(),
        ], JSON_THROW_ON_ERROR));
        $waiting = false;
        do {
            $waiting = DB::table('performance_schema.data_lock_waits as w')
                ->join('performance_schema.threads as t', 't.THREAD_ID', '=', 'w.REQUESTING_THREAD_ID')
                ->where('t.PROCESSLIST_ID', $ready['connection_id'])->exists();
            if (! $waiting) {
                usleep(20000);
            }
        } while (! $waiting && hrtime(true) < $deadline && $worker->isRunning());
        expect($waiting)->toBeTrue('Competing transition must be waiting on the parent row lock.');
        $service = app(ImportStatusService::class);
        match ($terminal) {
            ImportRunStatus::Done => $service->markDone($run),
            ImportRunStatus::Canceled => $service->cancel($run),
            ImportRunStatus::Failed => $rowErrorsWinner ? $service->failFromRowErrors($run) : $service->fail($run, 'winning failure'),
        };
        $winning = $run->fresh()->getRawOriginal();
        DB::commit();
        $worker->wait();
        expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput())
            ->and($worker->getOutput())->toBe($terminal->value)
            ->and($run->fresh()->status)->toBe($terminal)
            ->and($run->fresh()->getRawOriginal())->toBe($winning)
            ->and($run->logs()->count())->toBe($terminal === ImportRunStatus::Done ? 0 : 1)
            ->and($run->fresh()->errors_count)->toBe($rowErrorsWinner ? 2 : ($terminal === ImportRunStatus::Failed ? 1 : 0))
            ->and($run->fresh()->warnings_count)->toBe($terminal === ImportRunStatus::Canceled ? 1 : 0);
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        if ($worker->isRunning()) {
            $worker->stop();
        }
    }
})->with(['cancel', 'fail', 'markDone', 'failFromRowErrors'])->with([[ImportRunStatus::Done, false], [ImportRunStatus::Failed, false], [ImportRunStatus::Canceled, false], [ImportRunStatus::Failed, true]]);

test('current vehicle registrations leave legacy keys immutable and adopt old reservations', function (): void {
    $legacy = '123:'.hash('sha256', 'https://example.test/old.jpg');
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::RunningRows, 'queued_images' => 1, 'queued_vehicle_image_keys' => [$legacy]]);
    $before = DB::table('import_run_payloads')->where('import_run_id', $run->id)->where('field', 'queued_vehicle_image_keys')->first();
    $tasks = app(ImportImageTasks::class);
    expect($tasks->enqueue($run, 'vehicle', 123, 'https://example.test/old.jpg'))->toBeFalse();
    expect($tasks->enqueue($run, 'vehicle', 123, 'https://example.test/new.jpg'))->toBeTrue();
    expect($tasks->enqueue($run, 'vehicle', 123, 'https://example.test/new.jpg'))->toBeFalse();
    expect($run->fresh()->queued_vehicle_image_keys)->toBe([$legacy])
        ->and($run->fresh()->queued_images)->toBe(2)
        ->and(DB::table('import_run_payloads')->where('import_run_id', $run->id)->where('field', 'queued_vehicle_image_keys')->first())->toEqual($before)
        ->and($run->logs()->whereNotNull('context->image_task')->count())->toBe(2);
});

test('rolled back row leaves no image task reservation or queued counter', function (): void {
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::RunningRows]);
    $tasks = app(ImportImageTasks::class);
    expect(fn () => app(ImportRowCommit::class)->run($run, 0, 'saved', function () use ($tasks, $run): void {
        $tasks->enqueue($run, 'vehicle', 123, 'https://example.test/rollback.jpg');
        throw new RuntimeException('row rollback');
    }))->toThrow(RuntimeException::class, 'row rollback');
    expect($run->fresh()->queued_images)->toBe(0)->and($run->logs()->count())->toBe(0);
    expect($tasks->enqueue($run, 'vehicle', 123, 'https://example.test/rollback.jpg'))->toBeTrue();
});

test('failed legacy restoration leaves the active archive guard in place', function (): void {
    $run = ImportRun::factory()->create(['prepared_rows' => ['snapshot_version' => 1]]);
    DB::table('import_run_payloads')->where('import_run_id', $run->id)->update(['sha256' => str_repeat('0', 64)]);
    $migration = require database_path('migrations/2026_11_04_000100_separate_import_run_payloads.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class)
        ->and(app(CatalogImportDatabaseGuards::class)->fullArchiveReady())->toBeTrue()
        ->and(DB::table('import_runs')->where('id', $run->id)->value('prepared_rows'))->toBeNull();
});
