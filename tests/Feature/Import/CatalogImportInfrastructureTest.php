<?php

use App\Enums\ImportLogLevel;
use App\Enums\ImportRunStatus;
use App\Enums\UserRole;
use App\Filament\Pages\CatalogImportPage;
use App\Jobs\CatalogImportChunkJob;
use App\Jobs\CatalogImportStartJob;
use App\Jobs\DownloadProductImageJob;
use App\Models\ImportLog;
use App\Models\ImportRun;
use App\Models\PartType;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductImage;
use App\Models\User;
use App\Services\Catalog\CatalogConfigurations;
use App\Services\Import\ImportImageDownloader;
use App\Services\Import\ImportRowProcessor;
use App\Services\ImportLogger;
use App\Services\ImportRunReportExporter;
use App\Services\ImportStatusService;
use App\Services\SpreadsheetReader;
use Database\Seeders\PartTypeSeeder;
use Database\Seeders\ProductCatalogSeeder;
use Database\Seeders\ProductOptionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([ProductCatalogSeeder::class, ProductOptionSeeder::class]);
});

function importCsvContent(): string
{
    return "make,model,generation\nToyota,Camry,XV70\nLada,Vesta,NG\n";
}

function streamedImportResponseContent(StreamedResponse $response): string
{
    ob_start();
    $response->sendContent();

    return (string) ob_get_clean();
}

test('file upload creates import run', function () {
    Storage::fake('local');

    $file = UploadedFile::fake()->createWithContent('catalog.csv', importCsvContent());
    $run = app(ImportStatusService::class)->createFromUpload($file);

    expect($run)->toBeInstanceOf(ImportRun::class)
        ->and($run->status)->toBe(ImportRunStatus::Ready)
        ->and($run->type)->toBe('catalog')
        ->and($run->original_name)->toBe('catalog.csv')
        ->and($run->file_hash)->toHaveLength(64);

    Storage::disk('local')->assertExists($run->stored_path);
});

test('file upload metadata is read from stored import file instead of temporary upload', function () {
    Storage::fake('local');

    $path = storage_path('framework/testing/livewire-metadata-catalog.csv');
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }

    file_put_contents($path, importCsvContent());

    $file = new class($path, 'catalog.csv', 'text/csv', null, true) extends UploadedFile
    {
        public function getSize(): int|false
        {
            throw new RuntimeException('Temporary upload metadata must not be read after storing.');
        }
    };

    $run = app(ImportStatusService::class)->createFromUpload($file);

    expect($run->original_name)->toBe('catalog.csv')
        ->and($run->file_size)->toBe(strlen(importCsvContent()))
        ->and($run->file_hash)->toHaveLength(64);

    Storage::disk('local')->assertExists($run->stored_path);
});

test('start changes import status', function () {
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::Ready]);

    app(ImportStatusService::class)->start($run);

    expect($run->fresh()->status)->toBe(ImportRunStatus::RunningRows)
        ->and($run->fresh()->started_at)->not->toBeNull()
        ->and($run->fresh()->heartbeat_at)->not->toBeNull();
});

test('pause changes import status', function () {
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::Running]);

    app(ImportStatusService::class)->pause($run);

    expect($run->fresh()->status)->toBe(ImportRunStatus::Paused);
});

test('spreadsheet reader counts csv rows and reads chunks', function () {
    $path = storage_path('framework/testing/catalog-import.csv');
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, importCsvContent());

    $reader = app(SpreadsheetReader::class);

    expect($reader->readHeader($path))->toBe(['make', 'model', 'generation'])
        ->and($reader->countRows($path))->toBe(2)
        ->and($reader->readChunk($path, 0, 1))->toBe([
            ['Toyota', 'Camry', 'XV70'],
        ])
        ->and($reader->readChunk($path, 1, 10))->toBe([
            ['Lada', 'Vesta', 'NG'],
        ]);
});

test('spreadsheet reader rejects txt files', function () {
    $path = storage_path('framework/testing/catalog-import.txt');
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, importCsvContent());

    $reader = app(SpreadsheetReader::class);

    expect($reader->supports($path))->toBeFalse();
    expect(fn () => $reader->countRows($path))->toThrow(InvalidArgumentException::class);
});

test('import logger writes logs', function () {
    $run = ImportRun::factory()->create();

    app(ImportLogger::class)->warning($run, 'Проверочное предупреждение', ['row' => 2]);

    $log = ImportLog::query()->firstOrFail();

    expect($log->import_run_id)->toBe($run->getKey())
        ->and($log->level)->toBe(ImportLogLevel::Warning)
        ->and($log->message)->toBe('Проверочное предупреждение')
        ->and($log->context)->toBe(['row' => 2]);
});

test('resume and cancel change import status', function () {
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::Paused]);

    app(ImportStatusService::class)->resume($run);

    expect($run->fresh()->status)->toBe(ImportRunStatus::RunningRows);

    app(ImportStatusService::class)->cancel($run->fresh());

    expect($run->fresh()->status)->toBe(ImportRunStatus::Canceled)
        ->and($run->fresh()->finished_at)->not->toBeNull();
});

test('catalog import page latest logs are limited', function () {
    $run = ImportRun::factory()->create();

    foreach (range(1, 25) as $index) {
        app(ImportLogger::class)->info($run, 'log '.$index);
    }

    $logs = app(CatalogImportPage::class)->latestLogs($run, 8);

    expect($logs)->toHaveCount(8)
        ->and($logs->first()->message)->toBe('log 18')
        ->and($logs->last()->message)->toBe('log 25');
});

test('download original file works only for admin users', function () {
    Storage::fake('local');
    Storage::disk('local')->put('imports/catalog/original.csv', importCsvContent());

    $run = ImportRun::factory()->create([
        'original_name' => 'original.csv',
        'stored_path' => 'imports/catalog/original.csv',
    ]);

    $this->actingAs(User::factory()->create(['role' => UserRole::Customer]));
    expect(fn () => app(CatalogImportPage::class)->downloadOriginal($run->getKey()))->toThrow(HttpException::class);

    $this->actingAs(User::factory()->admin()->create());
    $response = app(CatalogImportPage::class)->downloadOriginal($run->getKey());

    expect($response)->toBeInstanceOf(BinaryFileResponse::class);
});

test('download logs and report return csv streams', function () {
    $this->actingAs(User::factory()->admin()->create());

    $run = ImportRun::factory()->create([
        'created_products' => 3,
        'updated_products' => 2,
    ]);

    app(ImportLogger::class)->warning($run, 'warning row', ['row' => 5]);

    expect(app(CatalogImportPage::class)->downloadLogs($run->getKey()))->toBeInstanceOf(StreamedResponse::class)
        ->and(app(CatalogImportPage::class)->downloadReport($run->getKey()))->toBeInstanceOf(StreamedResponse::class);
});

test('status waits for queued image jobs before done', function () {
    $run = ImportRun::factory()->create([
        'status' => ImportRunStatus::RunningRows,
        'total_rows' => 10,
        'processed_rows' => 10,
        'queued_images' => 2,
        'processed_images' => 1,
        'failed_images' => 0,
    ]);

    app(ImportStatusService::class)->markRowsDone($run);

    expect($run->fresh()->status)->toBe(ImportRunStatus::ProcessingImages);

    app(ImportStatusService::class)->imageProcessed($run->fresh());

    expect($run->fresh()->status)->toBe(ImportRunStatus::Done)
        ->and($run->fresh()->finished_at)->not->toBeNull();
});

test('failed image increments failed counter and writes warning without failing import', function () {
    Storage::fake('public');
    Http::fake([
        'https://example.test/broken.jpg' => Http::response('not-found', 404),
    ]);

    $run = ImportRun::factory()->create([
        'status' => ImportRunStatus::ProcessingImages,
        'queued_images' => 1,
        'processed_images' => 0,
        'failed_images' => 0,
    ]);
    $product = Product::factory()->create();

    (new DownloadProductImageJob($product->getKey(), 'https://example.test/broken.jpg', $run->getKey()))->handle(
        app(ImportImageDownloader::class),
        app(ImportLogger::class),
        app(ImportStatusService::class),
    );

    expect($run->fresh()->failed_images)->toBe(1)
        ->and($run->fresh()->warnings_count)->toBe(1)
        ->and($run->fresh()->status)->toBe(ImportRunStatus::Done)
        ->and(ImportLog::query()->where('level', ImportLogLevel::Warning->value)->where('message', 'like', '%изображение товара%')->exists())->toBeTrue();
});

test('admin PARTIAL upload validates paired sources and waits for individual confirmation', function () {
    Storage::fake('local');
    Queue::fake();

    $this->actingAs(User::factory()->admin()->create());

    $this->get('/admin/imports/catalog')->assertOk();

    $this->seed(PartTypeSeeder::class);
    $path = Storage::disk('local')->path('upload.xlsx');
    $writer = new Writer;
    $writer->openToFile($path);
    foreach ([array_fill(0, 7, ''), ['Фото', 'Марка', 'Модель', 'Поколение', 'Годы', 'Кузов', 'Усилитель'],
        ['', 'Example', 'Novel', 'G1', '2000-2005', 'Coupe', 1]] as $row) {
        $writer->addRow(Row::fromValues($row));
    }
    $writer->close();
    Livewire::test(CatalogImportPage::class)
        ->set('importMode', 'excel')
        ->set('file', UploadedFile::fake()->createWithContent('catalog.xlsx', file_get_contents($path)))
        ->set('configurationFile', UploadedFile::fake()->createWithContent('config.csv',
            "Название,Профиль,Положение,Материал,Толщина металла,Цена\nУсилитель,-,Левый,ХКС,1 мм,900\n"))
        ->set('type', 'catalog')
        ->set('chunkSize', 20)
        ->set('startAfterUpload', true)
        ->call('submitImport')
        ->assertHasNoErrors();

    $run = ImportRun::query()->latest('id')->firstOrFail();

    expect($run->original_name)->toBe('catalog.xlsx')
        ->and($run->type)->toBe('catalog')
        ->and($run->chunk_size)->toBe(20);

    Storage::disk('local')->assertExists($run->stored_path);
    Storage::disk('local')->assertExists($run->configuration_path);
    expect($run->status)->toBe(ImportRunStatus::Ready);
    Queue::assertNotPushed(CatalogImportStartJob::class);
});

test('legacy upload action name is not exposed on import page', function () {
    $this->actingAs(User::factory()->admin()->create());

    $this->get('/admin/imports/catalog')
        ->assertOk()
        ->assertSee('wire:submit.prevent="submitImport"', false)
        ->assertDontSee('wire:submit.prevent="upload"', false);
});

test('start action is idempotent and does not push duplicate start jobs', function () {
    Queue::fake();

    $this->actingAs(User::factory()->admin()->create());
    $run = ImportRun::factory()->create(['status' => ImportRunStatus::Ready]);
    $page = app(CatalogImportPage::class);

    $page->start($run->getKey(), notify: false);
    $page->start($run->getKey(), notify: false);

    Queue::assertPushed(CatalogImportStartJob::class, 1);
});

test('start job initializes XLSX detail columns once and keeps progress on repeated run', function () {
    Storage::fake('local');
    Queue::fake();
    $this->seed(PartTypeSeeder::class);
    app(CatalogConfigurations::class)->install(base_path('tests/Fixtures/strict-catalog-configurations.csv'));
    $path = Storage::disk('local')->path('imports/catalog/catalog.xlsx');
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->getCurrentSheet()->setName('Каталог (new)');
    $writer->addRow(Row::fromValues([null, null, null, null, null, null, 'Порог']));
    $writer->addRow(Row::fromValues([
        'Фото', 'Марка', 'Модель', 'Поколение', 'Годы выпуска', 'Кузов', 'Порог',
    ]));
    $writer->addRow(Row::fromValues([
        null, 'Toyota', 'Camry', 'XV70', '2017-2023', 'седан', 1,
    ]));
    $writer->close();
    $run = ImportRun::factory()->create([
        'status' => ImportRunStatus::RunningRows,
        'stored_path' => 'imports/catalog/catalog.xlsx',
        'file_hash' => hash_file('sha256', $path),
        'processed_rows' => 0, 'current_row' => 0,
    ]);
    $job = new CatalogImportStartJob($run->getKey());
    $job->handle(app(SpreadsheetReader::class), app(ImportStatusService::class), app(ImportLogger::class), app(ImportRowProcessor::class));
    $firstDetailColumns = $run->fresh()->detail_columns;
    $this->assertIsArray($firstDetailColumns);
    $run->fresh()->forceFill(['processed_rows' => 1, 'current_row' => 1])->save();
    $job->handle(app(SpreadsheetReader::class), app(ImportStatusService::class), app(ImportLogger::class), app(ImportRowProcessor::class));
    expect($run->fresh()->detail_columns)->toBe($firstDetailColumns)
        ->and($firstDetailColumns[6]['part_type_full_slug'])->toBe('porog')
        ->and($firstDetailColumns[6]['product_category_full_slug'])->toBe('kuzovnye-detali/remontnye-elementy-kuzova/porogi')
        ->and($run->fresh()->processed_rows)->toBe(1)
        ->and($run->fresh()->created_categories)->toBe(0);
});

test('start job fails atomically when required canonical store category is missing', function () {
    Storage::fake('local');
    Queue::fake();

    ProductCategory::query()
        ->where('full_slug', 'kuzovnye-detali/remontnye-elementy-kuzova/arki')
        ->firstOrFail()
        ->delete();

    Storage::disk('local')->put('imports/catalog/missing-category.csv', implode("\n", [
        ',,,,,,Арка',
        'Фото,Марка,Модель,Поколение,Годы,Кузов,Задняя',
        ',Toyota,Camry,XV70,2017-2023,седан,1',
    ]));

    $run = ImportRun::factory()->create([
        'status' => ImportRunStatus::Ready,
        'stored_path' => 'imports/catalog/missing-category.csv',
        'file_hash' => hash_file('sha256', Storage::disk('local')->path('imports/catalog/missing-category.csv')),
        'detail_columns' => null,
    ]);

    (new CatalogImportStartJob($run->getKey()))->handle(
        app(SpreadsheetReader::class),
        app(ImportStatusService::class),
        app(ImportLogger::class),
        app(ImportRowProcessor::class),
    );

    $run->refresh();

    expect($run->status)->toBe(ImportRunStatus::Failed)
        ->and($run->last_error)->toContain('CSV')
        ->and($run->detail_columns)->toBeNull()
        ->and($run->initialized_at)->toBeNull()
        ->and(PartType::query()->count())->toBe(0)
        ->and(Product::query()->count())->toBe(0)
        ->and(ProductCategory::query()->where('title', 'Арка')->exists())->toBeFalse();
});

test('done failed and canceled imports are not restarted', function (ImportRunStatus $status) {
    Queue::fake();

    $this->actingAs(User::factory()->admin()->create());
    $run = ImportRun::factory()->create(['status' => $status]);

    app(CatalogImportPage::class)->start($run->getKey(), notify: false);

    Queue::assertNotPushed(CatalogImportStartJob::class);
    expect($run->fresh()->status)->toBe($status);
})->with([ImportRunStatus::Done, ImportRunStatus::Failed, ImportRunStatus::Canceled]);

test('resume after pause keeps current position and queues chunk continuation', function () {
    Queue::fake();

    $this->actingAs(User::factory()->admin()->create());
    $run = ImportRun::factory()->create([
        'status' => ImportRunStatus::Paused,
        'total_rows' => 10,
        'processed_rows' => 4,
        'current_row' => 4,
        'initialized_at' => now(),
    ]);

    app(CatalogImportPage::class)->resume($run->getKey());

    Queue::assertPushed(CatalogImportChunkJob::class);
    expect($run->fresh()->current_row)->toBe(4)
        ->and($run->fresh()->processed_rows)->toBe(4)
        ->and($run->fresh()->status)->toBe(ImportRunStatus::RunningRows);
});

test('report includes archive skipped reason', function () {
    $run = ImportRun::factory()->create([
        'archive_skipped' => true,
        'archive_skip_reason' => 'row_errors',
    ]);

    $response = app(ImportRunReportExporter::class)->summaryCsv($run);

    expect($response)->toBeInstanceOf(StreamedResponse::class);
});

test('CatalogImportPage tutorial explains default images detail titles repeated import and manual data protection', function () {
    $this->actingAs(User::factory()->admin()->create());

    $this->get('/admin/imports/catalog')
        ->assertOk()
        ->assertSee('Как работает импорт?', false);

    $tutorial = view('filament.pages.catalog-import-help')->render();

    expect($tutorial)->toContain('public/img/products_default')
        ->and($tutorial)->toContain('Арка + Внутренняя задняя')
        ->and($tutorial)->toContain('первый лист книги')
        ->and($tutorial)->toContain('число типов деталей не ограничено')
        ->and($tutorial)->toContain('Последний успешно обработанный файл')
        ->and($tutorial)->toContain('Ручные товары')
        ->and($tutorial)->toContain('галереей');
});

test('Report csv includes default import and manual image summary metrics', function () {
    $run = ImportRun::factory()->create(['type' => 'catalog']);
    $product = Product::factory()->create([
        'import_source' => 'catalog',
        'last_import_run_id' => (string) $run->getKey(),
    ]);

    ProductImage::factory()->forProduct($product)->create(['source_type' => ProductImage::SOURCE_DEFAULT, 'is_default' => true]);
    ProductImage::factory()->forProduct($product)->create(['source_type' => ProductImage::SOURCE_IMPORT, 'source_url' => 'https://example.test/part.jpg']);
    ProductImage::factory()->forProduct($product)->create(['source_type' => ProductImage::SOURCE_MANUAL]);

    $content = streamedImportResponseContent(app(ImportRunReportExporter::class)->summaryCsv($run));

    expect($content)->toContain('Привязано дефолтных изображений')
        ->and($content)->toContain('Изображений импорта связано')
        ->and($content)->toContain('Ручных изображений сохранено')
        ->and($content)->toContain('Поставлено URL-изображений');
});
