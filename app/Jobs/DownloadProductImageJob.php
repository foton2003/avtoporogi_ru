<?php

namespace App\Jobs;

use App\Models\ImportRun;
use App\Models\Product;
use App\Services\Catalog\CatalogImportContext;
use App\Services\Import\ImportImageDownloader;
use App\Services\Import\ImportImageRetry;
use App\Services\Import\ImportImageTasks;
use App\Services\ImportLogger;
use App\Services\ImportStatusService;
use App\Services\Media\ImageDownloadService;
use App\Services\Search\CatalogSearchSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class DownloadProductImageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 420;

    public bool $failOnTimeout = true;

    public ?string $imageTaskToken = null;

    public int $imageTaskEpoch = 0;

    public bool $preserveMain = false;

    public array $sourceContext = [];

    // Queue waiting time must not consume an execution deadline. Laravel enforces
    // $tries and the durable image_task ledger independently of queue age.
    public ?int $retryOfLogId = null;

    public array $retryGuard = [];

    public array $retrySourceUrls = [];

    public function __construct(public int $productId, public string $url, public ?int $importRunId = null, bool $preserveMain = false)
    {
        $this->preserveMain = $preserveMain;
    }

    public function imageRetryProtocol(): int
    {
        return 1;
    }

    public function handle(ImportImageDownloader $downloader, ImportLogger $logger, ImportStatusService $statusService): void
    {
        $tasks = app(ImportImageTasks::class);
        $claim = $tasks->start($this, 'product');
        if ($claim['state'] === 'parked') {
            $this->delete();

            return;
        }
        if ($claim['state'] === 'busy') {
            $this->release(30);

            return;
        }
        if ($claim['state'] !== 'run') {
            return;
        }
        $this->imageTaskToken = $claim['token'];
        $run = $this->importRunId ? ImportRun::find($this->importRunId) : null;
        $product = Product::find($this->productId);
        if (! $product) {
            $tasks->complete($this, 'product', false, ['error' => 'Товар для изображения не найден.'], $this->imageTaskToken);

            return;
        }
        $success = false;
        $details = [];
        try {
            if ($this->retryOfLogId !== null) {
                app(ImportImageRetry::class)->assertTarget($this, 'product');
            }
            $download = function () use ($downloader, $product, $tasks, &$details): void {
                $media = app(ImageDownloadService::class);
                $sources = $this->retryGuard !== [] ? ['urls' => $this->retrySourceUrls, 'warnings' => []] : $media->productImageSources($this->url);
                $details = ['warnings' => $sources['warnings'], 'saved_urls' => [], 'failed_sources' => []];
                foreach ($sources['urls'] as $url) {
                    try {
                        if ($this->retryGuard !== []) {
                            $downloader->download($product, $url, true, $this);
                        } else {
                            $this->preserveMain ? $downloader->download($product, $url, true) : $downloader->download($product, $url);
                        }
                        $details['saved_urls'][] = $url;
                    } catch (Throwable $error) {
                        $details['failed_sources'][] = ['url' => $url, 'result' => 'existing_images_preserved'] + $tasks->failure($error);
                    }
                }
                if ($details['failed_sources'] !== []) {
                    throw new \RuntimeException('Не все изображения источника загружены.');
                }
            };
            if ($this->preserveMain && $run?->import_mode === 'safe_partial') {
                $original = $download;
                $download = fn () => CatalogImportContext::run($run->id, $original);
            }
            $run?->isSnapshotCatalogImport() ? CatalogSearchSync::withoutSyncing($download) : $download();
            $success = true;
        } catch (Throwable $e) {
            $details = $details + $tasks->failure($e);
        }
        if (! $success && $tasks->retry($this, 'product', $details)) {
            return;
        }
        $tasks->complete($this, 'product', $success, $details, $this->imageTaskToken);
    }

    public function failed(Throwable $e): void
    {
        app(ImportImageTasks::class)->complete($this, 'product', false, ['error' => $e->getMessage(), 'attempts_exhausted' => true]);
    }
}
