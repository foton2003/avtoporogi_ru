<?php

use App\Enums\ImportRunStatus;
use App\Jobs\CatalogImportChunkJob;
use App\Jobs\CatalogImportStartJob;
use App\Models\ImportRun;
use App\Models\Order;
use App\Models\ProductImage;
use App\Services\Catalog\CatalogConfigurationInstallation;
use App\Services\Import\CatalogImportStartState;
use App\Services\Import\ImportProgressService;
use App\Services\ImportStatusService;
use App\Services\SpreadsheetReader;
use Database\Seeders\ProductCatalogSeeder;
use Database\Seeders\ProductOptionSeeder;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FullStartDatabase;

require_once __DIR__.'/../../Support/FullStartFixture.php';

afterEach(fn () => FullStartDatabase::finish());

beforeEach(function (): void {
    FullStartDatabase::prepare();
    Storage::fake('local');
    Storage::fake('public');
    Queue::fake();
    $this->seed([ProductCatalogSeeder::class, ProductOptionSeeder::class]);
});

function startSafetyRows(string $table): array
{
    return DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
}

function startSafetyFailure(ImportRun $run): void
{
    expect($run->fresh()->status)->toBe(ImportRunStatus::Failed)
        ->and($run->fresh()->initialized_at)->toBeNull()->and($run->fresh()->total_rows)->toBe(0);
    expect(DB::table('catalog_import_snapshot_items')->where('import_run_id', $run->id)->count())->toBe(0);
    Queue::assertNotPushed(CatalogImportChunkJob::class);
}

test('FULL initialization is idempotent and preparation is outside the write transaction', function (): void {
    $f = startPerformanceFixture(3);
    ProductImage::factory()->create(['product_id' => 1, 'is_main' => true, 'source_type' => 'manual']);
    $order = Order::factory()->create();
    DB::table('order_items')->insert(['order_id' => $order->id, 'product_id' => 1, 'product_variant_id' => 1,
        'title' => 'Historical order', 'title_snapshot' => 'Historical order', 'price_snapshot' => 125, 'total_snapshot' => 125, 'quantity' => 1, 'price' => 125, 'total' => 125]);
    $before = [];
    foreach (['products', 'product_variants', 'product_fitments', 'product_images', 'orders', 'order_items'] as $table) {
        $before[$table] = startSafetyRows($table);
    }
    $review = app(CatalogConfigurationInstallation::class)->previewImport($f['run']);
    app(CatalogConfigurationInstallation::class)->confirmImport($f['run'], $f['admin'], $review['confirmation']);
    $depths = [];
    Event::listen(MessageLogged::class, function ($event) use (&$depths): void {
        if ($event->message === 'catalog_import.phase' && in_array($event->context['stage'], ['full.variants', 'start.preflight', 'start.confirmation'])) {
            $depths[] = DB::transactionLevel();
        }
    });
    $job = new CatalogImportStartJob($f['run']->id);
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);
    expect($f['run']->fresh()->total_rows)->toBe(3)->and($depths)->not->toBeEmpty()
        ->and(array_unique($depths))->toBe([0]);
    Queue::assertPushed(CatalogImportChunkJob::class, 1);
    foreach ($before as $table => $rows) {
        expect(startSafetyRows($table))->toBe($rows);
    }
});

test('changed confirmed files are refused before any catalogue application', function (string $file): void {
    $f = startPerformanceFixture(1);
    file_put_contents($f[$file], 'changed');
    app()->call([new CatalogImportStartJob($f['run']->id), 'handle']);
    startSafetyFailure($f['run']);
})->with(['xlsx', 'csv']);

test('changed catalogue after confirmation requires a new preview', function (string $table, array $change): void {
    $f = startPerformanceFixture(1);
    DB::table($table)->where('id', 1)->update($change);
    app()->call([new CatalogImportStartJob($f['run']->id), 'handle']);
    startSafetyFailure($f['run']);
})->with([
    ['products', ['title' => 'Manual edit']],
    ['product_variants', ['price' => 777]],
    ['product_fitments', ['note' => 'Only special body']],
    ['vehicle_generations', ['body' => 'Other body']],
]);

test('catalogue files and prepared rows changed during computation fail the final fence', function (string $change): void {
    $f = startPerformanceFixture(1);
    $changed = false;
    Event::listen(MessageLogged::class, function ($event) use ($f, $change, &$changed): void {
        if ($changed || $event->message !== 'catalog_import.phase' || $event->context['stage'] !== 'start.confirmation') {
            return;
        }
        $changed = true;
        match ($change) {
            'catalogue' => DB::table('product_variants')->where('id', 1)->update(['price' => 777]),
            'csv' => file_put_contents($f['csv'], 'tampered'),
            'xlsx' => file_put_contents($f['xlsx'], 'tampered'),
            'jsonl' => file_put_contents($f['xlsx'].'.rows.jsonl', '{}'),
            'decision' => DB::table('import_runs')->where('id', $f['run']->id)->update(['configuration_confirmed_hash' => str_repeat('a', 64)]),
        };
    });
    app()->call([new CatalogImportStartJob($f['run']->id), 'handle']);
    expect($changed)->toBeTrue();
    startSafetyFailure($f['run']);
})->with(['catalogue', 'csv', 'xlsx', 'jsonl', 'decision']);

test('snapshot exception rolls back matrix changes and database queue insertion', function (): void {
    $f = startPerformanceFixture(1);
    file_put_contents($f['csv'], str_replace('125', '150', file_get_contents($f['csv'])));
    $f['run']->forceFill(['configuration_hash' => hash_file('sha256', $f['csv'])])->save();
    $installation = app(CatalogConfigurationInstallation::class);
    $review = $installation->previewImport($f['run']);
    $installation->confirmImport($f['run'], $f['admin'], $review['confirmation']);
    $before = startSafetyRows('catalog_configurations');
    config(['queue.default' => 'database', 'queue.connections.database.connection' => config('database.default')]);
    Queue::swap(Queue::getFacadeRoot()->queue);
    DB::listen(function ($query): void {
        if (preg_match('/^insert into ["`]?catalog_import_snapshot_items/', $query->sql)) {
            throw new RuntimeException('Injected snapshot interruption');
        }
    });
    app()->call([new CatalogImportStartJob($f['run']->id), 'handle']);
    expect($f['run']->fresh()->status)->toBe(ImportRunStatus::Failed)
        ->and($f['run']->fresh()->initialized_at)->toBeNull()
        ->and(startSafetyRows('catalog_configurations'))->toBe($before)
        ->and(DB::table('catalog_import_snapshot_items')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0);
});

test('first database chunk and initialization commit together and duplicates enqueue nothing', function (): void {
    $f = startPerformanceFixture(1);
    config(['queue.default' => 'database', 'queue.connections.database.connection' => config('database.default')]);
    Queue::swap(Queue::getFacadeRoot()->queue);
    $job = new CatalogImportStartJob($f['run']->id);
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);
    expect(DB::table('jobs')->count())->toBe(1)->and($f['run']->fresh()->initialized_at)->not->toBeNull();
    $payload = json_decode(DB::table('jobs')->value('payload'), true);
    expect($payload['data']['commandName'])->toBe(CatalogImportChunkJob::class);
});

test('fresh deserialized timeout or exhausted callback fails only the owned uninitialized start', function (string $error): void {
    $f = startPerformanceFixture(1);
    $job = new CatalogImportStartJob($f['run']->id);
    app(CatalogImportStartState::class)->claim($job);
    $copy = unserialize(serialize($job));
    $copy->failed($error === 'timeout' ? new TimeoutExceededException('600 seconds') : new MaxAttemptsExceededException('tries exhausted'));
    startSafetyFailure($f['run']);
    $copy->failed(new RuntimeException('duplicate'));
    expect($f['run']->fresh()->last_error)->toBe($error === 'timeout' ? '600 seconds' : 'tries exhausted');
})->with(['timeout', 'attempts']);

test('a previous owner cannot fail a new worker and an initialized run cannot be failed by startup', function (): void {
    $f = startPerformanceFixture(1);
    $old = new CatalogImportStartJob($f['run']->id);
    $new = new CatalogImportStartJob($f['run']->id);
    $state = app(CatalogImportStartState::class);
    $state->claim($old);
    $this->travel(11)->minutes();
    $state->claim($new);
    $old->failed(new RuntimeException('late old failure'));
    expect($f['run']->fresh()->status)->toBe(ImportRunStatus::RunningRows);
    $f['run']->refresh()->forceFill(['initialized_at' => now(), 'total_rows' => 1])->save();
    $new->failed(new RuntimeException('late startup failure'));
    expect($f['run']->fresh()->status)->toBe(ImportRunStatus::RunningRows);
});

test('pause during preparation remains paused and releases only the paused owners lease', function (): void {
    $f = startPerformanceFixture(1);
    Event::listen(MessageLogged::class, function ($event) use ($f): void {
        if ($event->message === 'catalog_import.phase' && $event->context['stage'] === 'start.confirmation') {
            app(ImportStatusService::class)->pause($f['run']);
        }
    });
    app()->call([new CatalogImportStartJob($f['run']->id), 'handle']);
    expect($f['run']->fresh()->status)->toBe(ImportRunStatus::Paused)
        ->and($f['run']->fresh()->initialized_at)->toBeNull()->and($f['run']->fresh()->prepared_rows['startup']['until'])->toBe(0);
    Queue::assertNotPushed(CatalogImportChunkJob::class);
});

test('live leases duplicate execution and parallel imports cannot race the catalogue', function (): void {
    $f = startPerformanceFixture(1);
    $state = app(CatalogImportStartState::class);
    $job = new CatalogImportStartJob($f['run']->id);
    $state->claim($job);
    expect($state->claim(new CatalogImportStartJob($f['run']->id)))->toBeNull();
    $other = ImportRun::factory()->create(['type' => 'catalog', 'import_mode' => 'full', 'status' => ImportRunStatus::Ready]);
    expect(fn () => $state->claim(new CatalogImportStartJob($other->id)))->toThrow(RuntimeException::class, 'Другой импорт');
    $this->travel(10)->minutes();
    config(['queue.default' => 'database', 'queue.connections.database.connection' => config('database.default')]);
    expect($state->reconcile($f['run'], true))->toBe('live_or_recent')
        ->and($f['run']->fresh()->status)->toBe(ImportRunStatus::RunningRows);
});

test('abandoned legacy starts are visible without writes and explicit reconciliation never resumes them', function (bool $heartbeat): void {
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::RunningRows, 'import_mode' => 'full', 'initialized_at' => null,
        'total_rows' => 0, 'processed_rows' => 0, 'current_row' => 0, 'started_at' => now()->subHour(), 'heartbeat_at' => $heartbeat ? now()->subHour() : null]);
    config(['queue.default' => 'database', 'queue.connections.database.connection' => config('database.default'), 'queue.connections.database.retry_after' => 660]);
    expect(app(ImportProgressService::class)->statusLabel($run))->toContain('Запуск прерван');
    $this->artisan('catalog-import:recover-starts')->assertSuccessful();
    expect($run->fresh()->status)->toBe(ImportRunStatus::RunningRows);
    $this->artisan('catalog-import:recover-starts', ['run' => $run->id, '--apply' => true])->assertSuccessful();
    expect($run->fresh()->status)->toBe(ImportRunStatus::Failed)->and(DB::table('jobs')->count())->toBe(0);
})->with([true, false]);

test('pending reserved unknown queues paused or partially processed runs are never reconciled as abandoned', function (string $case): void {
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::RunningRows, 'import_mode' => 'full', 'initialized_at' => null,
        'total_rows' => 0, 'processed_rows' => 0, 'current_row' => 0, 'started_at' => now()->subHour(), 'heartbeat_at' => now()->subHour()]);
    config(['queue.default' => 'database', 'queue.connections.database.connection' => config('database.default')]);
    if (in_array($case, ['queued', 'reserved', 'unknown'], true)) {
        Queue::swap(Queue::getFacadeRoot()->queue);
        Queue::connection('database')->push(new CatalogImportStartJob($run->id), '', 'imports');
        if ($case === 'reserved') {
            DB::table('jobs')->update(['reserved_at' => now()->timestamp]);
        }
        if ($case === 'unknown') {
            DB::table('jobs')->update(['payload' => '{}']);
        }
    } elseif ($case === 'paused') {
        $run->update(['status' => ImportRunStatus::Paused]);
    } elseif ($case === 'images') {
        $run->update(['import_mode' => 'images']);
    } elseif ($case === 'processed') {
        $run->update(['processed_rows' => 1]);
    } else {
        config(['queue.default' => 'redis']);
    }
    expect(app(CatalogImportStartState::class)->reconcile($run, true))->not->toBe('failed_stale_start');
    expect($run->fresh()->status)->not->toBe(ImportRunStatus::Failed);
})->with(['queued', 'reserved', 'unknown', 'paused', 'processed', 'redis', 'images']);

test('replayed JSONL has the same catalogue rows and cannot survive artifact tampering', function (): void {
    $f = startPerformanceFixture(2);
    $reader = app(SpreadsheetReader::class);
    $before = iterator_to_array($reader->catalogRows($f['xlsx']));
    $prepared = $reader->prepareRows($f['xlsx']);
    $headers = $reader->readMergedDetailHeaders($f['xlsx']);
    $replay = fn () => iterator_to_array($reader->catalogRows($f['xlsx']));
    expect($reader->withPreparedRows($f['xlsx'], $prepared, $headers, $replay))->toBe($before);
    file_put_contents($prepared['path'], 'corrupt');
    expect(fn () => $reader->withPreparedRows($f['xlsx'], $prepared, $headers, $replay))->toThrow(RuntimeException::class);
    expect(iterator_to_array($reader->catalogRows($f['xlsx'])))->toBe($before);
});

test('real database queue timeout and pre-execution exhaustion run Laravel fresh failed callbacks', function (string $failure): void {
    $f = startPerformanceFixture(1);
    config(['queue.default' => 'database', 'queue.connections.database.connection' => config('database.default'), 'queue.connections.database.retry_after' => 660]);
    Queue::swap(Queue::getFacadeRoot()->queue);
    $job = new CatalogImportStartJob($f['run']->id);
    Queue::connection('database')->push($job, '', 'imports');
    if ($failure === 'attempts') {
        DB::table('jobs')->update(['attempts' => 3]);
    }
    $delivery = Queue::connection('database')->pop('imports');
    expect($delivery)->not->toBeNull();
    $running = unserialize($delivery->payload()['data']['command']);
    $running->setJob($delivery);
    app(CatalogImportStartState::class)->claim($running);
    if ($failure === 'timeout') {
        $delivery->fail(new TimeoutExceededException('600 second startup timeout'));
    } else {
        $this->travel(12)->minutes();
        expect(fn () => app('queue.worker')->process('database', $delivery, new WorkerOptions(maxTries: 3)))
            ->toThrow(MaxAttemptsExceededException::class);
    }
    expect($f['run']->fresh()->status)->toBe(ImportRunStatus::Failed)
        ->and($f['run']->fresh()->initialized_at)->toBeNull()->and(DB::table('jobs')->count())->toBe(0);
})->with(['timeout', 'attempts']);

test('an expired owner cannot apply even when its token was never stolen', function (): void {
    $f = startPerformanceFixture(1);
    Event::listen(MessageLogged::class, function ($event): void {
        if ($event->message === 'catalog_import.phase' && $event->context['stage'] === 'start.confirmation') {
            Carbon::setTestNow(now()->addMinutes(11));
        }
    });
    app()->call([new CatalogImportStartJob($f['run']->id), 'handle']);
    startSafetyFailure($f['run']);
});

test('inventory updates during preparation remain allowed and are preserved', function (): void {
    $f = startPerformanceFixture(1);
    Event::listen(MessageLogged::class, function ($event): void {
        if ($event->message === 'catalog_import.phase' && $event->context['stage'] === 'start.confirmation') {
            DB::table('product_variants')->where('id', 1)->update(['stock_quantity' => 7, 'updated_at' => now()]);
        }
    });
    app()->call([new CatalogImportStartJob($f['run']->id), 'handle']);
    expect($f['run']->fresh()->initialized_at)->not->toBeNull()
        ->and(DB::table('product_variants')->where('id', 1)->value('stock_quantity'))->toBe(7);
});

test('confirmation computes outside a transaction and rejects concurrent catalogue changes atomically', function (): void {
    $f = startPerformanceFixture(1);
    $f['run']->refresh()->forceFill(['configuration_confirmed_at' => null])->save();
    $installation = app(CatalogConfigurationInstallation::class);
    $review = $installation->previewImport($f['run']);
    Event::listen(MessageLogged::class, function ($event): void {
        if ($event->message === 'catalog_import.phase' && $event->context['stage'] === 'confirmation.review') {
            expect(DB::transactionLevel())->toBe(0);
            DB::table('products')->where('id', 1)->update(['title' => 'Concurrent manual change']);
        }
    });
    expect(fn () => $installation->confirmImport($f['run'], $f['admin'], $review['confirmation']))->toThrow(RuntimeException::class, 'Каталог изменился');
    expect($f['run']->fresh()->configuration_confirmed_at)->toBeNull()
        ->and($f['run']->fresh()->status)->toBe(ImportRunStatus::Ready);
    Queue::assertNotPushed(CatalogImportStartJob::class);
});

test('a failed delivery before claiming cannot strand an uninitialized run', function (): void {
    $f = startPerformanceFixture(1);
    app(ImportStatusService::class)->start($f['run']);
    $job = new CatalogImportStartJob($f['run']->id);
    $job->failed(new MaxAttemptsExceededException('Exhausted before handle'));
    startSafetyFailure($f['run']);
});
