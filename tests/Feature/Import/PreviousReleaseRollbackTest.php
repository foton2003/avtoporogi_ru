<?php

use App\Enums\ImportRunStatus;
use App\Jobs\CatalogImportChunkJob;
use App\Jobs\CatalogImportStartJob;
use App\Models\ImportRun;
use App\Services\Catalog\CatalogConfigurationInstallation;
use App\Services\Catalog\CatalogImportDatabaseGuards;
use App\Services\Catalog\CatalogImportProtections;
use Database\Seeders\ProductCatalogSeeder;
use Database\Seeders\ProductOptionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\Process\Process;
use Tests\Support\FullStartDatabase;

require_once __DIR__.'/../../Support/FullStartFixture.php';

// A separate process/schema keeps historical immutable protection rows intact.
test('restored payloads and archive guard support actual previous release FULL start and archive', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Requires isolated MySQL and the b921ed8 checkout at PREVIOUS_RELEASE_ROOT.');
    }
    FullStartDatabase::prepare();
    Storage::fake('local');
    Storage::fake('public');
    Queue::fake();
    $this->seed([ProductCatalogSeeder::class, ProductOptionSeeder::class]);
    $fixture = startPerformanceFixture(10);
    $run = $fixture['run'];
    app()->call([new CatalogImportStartJob($run->id), 'handle']);
    for ($i = 0; $i < 10 && $run->fresh()->status->isRowsRunning(); $i++) {
        app()->call([new CatalogImportChunkJob($run->id), 'handle']);
    }
    expect($run->fresh()->status)->toBe(ImportRunStatus::Done);
    $prior = $run->fresh();
    $writer = new Writer;
    $writer->openToFile($fixture['xlsx']);
    $writer->addRow(Row::fromValues(['', '', '', '', '', '', 'Startup module']));
    $writer->addRow(Row::fromValues(['Фото', 'Марка', 'Модель', 'Поколение', 'Годы', 'Кузов', 'Startup module']));
    for ($i = 1; $i <= 10; $i++) {
        $writer->addRow(Row::fromValues(['', 'Startup make', 'Model '.$i, 'First', '2000-2005', 'Body', $i === 10 ? 0 : 1]));
    }
    $writer->close();
    DB::transaction(fn () => app(CatalogImportProtections::class)->persist($prior->id, [10 => 'hold'], 2, str_repeat('a', 64)));
    $run = ImportRun::factory()->create(['type' => 'catalog', 'import_mode' => 'full', 'status' => ImportRunStatus::Ready,
        'stored_path' => basename($fixture['xlsx']), 'file_hash' => hash_file('sha256', $fixture['xlsx']),
        'configuration_path' => basename($fixture['csv']), 'configuration_hash' => hash_file('sha256', $fixture['csv'])]);
    $installation = app(CatalogConfigurationInstallation::class);
    $review = $installation->previewImport($run);
    expect($review['execution_allowed'])->toBeTrue();
    $installation->confirmImport($run, $fixture['admin'], $review['confirmation']);
    expect($run->fresh()->initialized_at)->toBeNull();
    $migration = require database_path('migrations/2026_11_04_000100_separate_import_run_payloads.php');
    $ddl = [];
    DB::listen(function ($event) use (&$ddl): void {
        if (str_contains(strtolower($event->sql), 'trigger')) {
            $ddl[] = $event->sql;
        }
    });
    $migration->down();
    $name = 'cip_'.substr(hash('sha256', 'products'), 0, 12).'_update_archive_v3';
    expect(DB::table('information_schema.triggers')->where('trigger_schema', DB::connection()->getDatabaseName())->where('trigger_name', $name)->exists())->toBeTrue();
    $create = array_search(true, array_map(fn ($sql) => str_contains($sql, 'CREATE TRIGGER '.$name), $ddl), true);
    $drop = array_search(true, array_map(fn ($sql) => str_contains($sql, 'DROP TRIGGER IF EXISTS '.str_replace('_v3', '_v4', $name)), $ddl), true);
    expect($create)->toBeInt()->and($drop)->toBeInt()->and($create)->toBeLessThan($drop);
    expect(fn () => DB::table('products')->where('id', 10)->update(['description' => 'unauthorized edit']))
        ->toThrow(QueryException::class);
    $worker = new Process([PHP_BINARY, base_path('tests/Support/PreviousReleaseFullWorker.php'), DB::connection()->getDatabaseName(), (string) $run->id, Storage::disk('local')->path(''), Storage::disk('public')->path('')], base_path(), ['APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'PREVIOUS_RELEASE_ROOT' => getenv('PREVIOUS_RELEASE_ROOT') ?: '/legacy']);
    $worker->setTimeout(120);
    $worker->run();
    expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput().$worker->getOutput());
    $result = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect($result['status'])->toBe('done')->and($result['errors'])->toBe(0)->and($result['archived'])->toBe(1)
        ->and($result['guard_source_sha256'])->toBe('ac2c09cf85322bd40c58a3bde4543bc8ce37b5ffdb0430b2f154f08f3e6ec913')
        ->and($run->fresh()->initialized_at)->not->toBeNull();
    file_put_contents(base_path('docs/import/binlog-2026-11-04/previous-release-result.json'), json_encode($result, JSON_PRETTY_PRINT));
    $migration->up();
    expect(app(CatalogImportDatabaseGuards::class)->fullArchiveReady())->toBeTrue();
});
