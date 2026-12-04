<?php

namespace App\Jobs;

use App\Models\CatalogImportPreview;
use App\Services\Import\CatalogImportPreviewService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class CatalogImportPreviewJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 600;

    public function __construct(public int $previewId, public int $revision, public bool $confirmation = false) {}

    public function backoff(): array
    {
        return [15, 60];
    }

    public function handle(CatalogImportPreviewService $previews): void
    {
        $previews->work($this->previewId, $this->revision, $this->confirmation);
    }

    public function failed(?Throwable $exception): void
    {
        CatalogImportPreview::whereKey($this->previewId)->where('revision', $this->revision)
            ->whereIn('state', ['queued', 'running', 'confirm_queued', 'confirming'])->update([
                'state' => 'failed', 'stage' => 'Подготовка не завершена', 'lease' => null, 'lease_until' => null,
                'error' => mb_substr($exception?->getMessage() ?? 'Задание превысило допустимое время или число попыток.', 0, 4000),
            ]);
    }
}
