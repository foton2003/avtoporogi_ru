<?php

use App\Enums\ImportRunStatus;
use App\Jobs\CatalogImportChunkJob;
use App\Jobs\CatalogImportStartJob;
use App\Services\Import\CatalogImportTiming;
use Database\Seeders\ProductCatalogSeeder;
use Database\Seeders\ProductOptionSeeder;
use Illuminate\Log\Events\MessageLogged;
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

test('representative FULL start records phase times memory and SQL counts', function (): void {
    $count = (int) (getenv('START_BENCH_PRODUCTS') ?: 100);
    $parts = (int) (getenv('START_BENCH_PARTS') ?: 1);
    $f = startPerformanceFixture($count, $parts);
    $metrics = $queries = [];
    Event::listen(MessageLogged::class, function ($event) use (&$metrics): void {
        if ($event->message === 'catalog_import.phase') {
            $metrics[] = $event->context;
        }
    });
    DB::listen(function ($event) use (&$queries): void {
        $stage = CatalogImportTiming::$stage ?? 'other';
        $queries[$stage]['count'] = ($queries[$stage]['count'] ?? 0) + 1;
    });
    if (function_exists('memory_reset_peak_usage')) {
        memory_reset_peak_usage();
    }
    $start = hrtime(true);
    app()->call([new CatalogImportStartJob($f['run']->id), 'handle']);
    $seconds = (hrtime(true) - $start) / 1e9;
    expect($f['run']->fresh()->initialized_at)->not->toBeNull()
        ->and($f['run']->fresh()->total_rows)->toBe($count)
        ->and($f['run']->fresh()->status)->toBe(ImportRunStatus::RunningRows);
    Queue::assertPushed(CatalogImportChunkJob::class, 1);
    // Batch-scaled ceiling: catches a product/variant-per-query regression without depending on wall time.
    $queryBudget = 600 + (int) ceil($count * $parts / 100) * 32 + (int) ceil($count / 100) * 12;
    expect(array_sum(array_column($queries, 'count')))->toBeLessThanOrEqual($queryBudget);
    if ($path = getenv('START_BENCH_OUTPUT')) {
        file_put_contents($path, json_encode(['vehicles' => $count, 'parts_per_vehicle' => $parts, 'products' => $count * $parts, 'variants' => $count * $parts * 8,
            'seconds' => $seconds, 'peak_mb' => memory_get_peak_usage(true) / 1048576, 'queries' => $queries, 'phases' => $metrics], JSON_PRETTY_PRINT));
    }
});
