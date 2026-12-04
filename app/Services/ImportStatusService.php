<?php

namespace App\Services;

use App\Enums\ImportLogLevel;
use App\Enums\ImportRunStatus;
use App\Models\ImportRun;
use App\Services\Catalog\CatalogPriceGuard;
use App\Services\Import\CatalogSafePartialImport;
use App\Services\Import\ImportImageRecovery;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ImportStatusService
{
    public function __construct(
        private readonly ImportLogger $logger,
        private readonly ImportRunStats $stats,
    ) {}

    public function createFromUpload(UploadedFile $file, string $type = 'catalog', int $chunkSize = 10): ImportRun
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'csv');
        $originalName = $file->getClientOriginalName();
        $mimeType = $this->safeUploadedMimeType($file);

        $storedPath = $file->storeAs(
            "imports/{$type}",
            Str::uuid()->toString().'.'.$extension,
            'local'
        );

        if (! is_string($storedPath)) {
            throw new RuntimeException('Не удалось сохранить файл импорта.');
        }

        return $this->createFromStoredPath(
            type: $type,
            originalName: $originalName,
            storedPath: $storedPath,
            mimeType: $mimeType ?? $this->storedMimeType($storedPath),
            fileSize: $this->storedFileSize($storedPath),
            chunkSize: $chunkSize,
        );
    }

    public function createFromStoredPath(
        string $type,
        string $originalName,
        string $storedPath,
        ?string $mimeType = null,
        ?int $fileSize = null,
        int $chunkSize = 10,
    ): ImportRun {
        $absolutePath = Storage::disk('local')->path($storedPath);

        $run = ImportRun::query()->create([
            'type' => $type,
            'status' => ImportRunStatus::Ready,
            'original_name' => $originalName,
            'stored_path' => $storedPath,
            'file_hash' => hash_file('sha256', $absolutePath),
            'file_size' => $fileSize ?? $this->storedFileSize($storedPath),
            'mime_type' => $mimeType ?? $this->storedMimeType($storedPath),
            'chunk_size' => $chunkSize,
        ]);

        $this->logger->info($run, 'Файл импорта загружен', [
            'original_name' => $originalName,
            'stored_path' => $storedPath,
            'file_size' => $run->file_size,
            'type' => $run->type,
            'chunk_size' => $run->chunk_size,
        ]);

        return $run;
    }

    private function safeUploadedMimeType(UploadedFile $file): ?string
    {
        try {
            $mimeType = $file->getClientMimeType();
        } catch (Throwable) {
            return null;
        }

        return is_string($mimeType) && $mimeType !== '' ? $mimeType : null;
    }

    private function storedFileSize(string $storedPath): ?int
    {
        try {
            $size = Storage::disk('local')->size($storedPath);

            if (is_int($size)) {
                return $size;
            }
        } catch (Throwable) {
            // Fall back to the absolute path below. Livewire temporary files can lose
            // metadata after they are moved, but the stored import file is stable.
        }

        $absolutePath = Storage::disk('local')->path($storedPath);
        $size = is_file($absolutePath) ? filesize($absolutePath) : false;

        return is_int($size) ? $size : null;
    }

    private function storedMimeType(string $storedPath): ?string
    {
        try {
            $mimeType = Storage::disk('local')->mimeType($storedPath);
        } catch (Throwable) {
            return null;
        }

        return is_string($mimeType) && $mimeType !== '' ? $mimeType : null;
    }

    public function start(ImportRun $run): ImportRun
    {
        if ($run->import_mode === 'safe_partial') {
            return app(CatalogSafePartialImport::class)->start($run);
        }
        $run->refresh();

        if ($run->isTerminal() || in_array($run->status, [ImportRunStatus::RunningRows, ImportRunStatus::Running, ImportRunStatus::ProcessingImages, ImportRunStatus::Paused], true)) {
            return $run;
        }

        if ($run->status !== ImportRunStatus::Ready) {
            return $run;
        }

        $run->forceFill([
            'status' => ImportRunStatus::RunningRows,
            'started_at' => $run->started_at ?? now(),
            'finished_at' => null,
            'last_error' => null,
            'heartbeat_at' => now(),
        ])->save();

        return $run->refresh();
    }

    public function pause(ImportRun $run): ImportRun
    {
        return DB::transaction(function () use ($run): ImportRun {
            $run = ImportRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            $run->refresh();

            if ($run->isActive() && $run->status !== ImportRunStatus::Paused) {
                $run->forceFill([
                    'status' => ImportRunStatus::Paused,
                    'prepared_rows' => array_replace($run->prepared_rows ?? [], ['paused_from_status' => $run->status->value]),
                    'heartbeat_at' => now(),
                ])->save();

                $this->logger->info($run, 'Импорт поставлен на паузу');
            }

            return $run->refresh();
        });
    }

    public function resume(ImportRun $run): ImportRun
    {
        if ($run->import_mode === 'safe_partial'
            && ! ($run->status === ImportRunStatus::Paused
                && ($run->prepared_rows['paused_from_status'] ?? null) === ImportRunStatus::ProcessingImages->value)) {
            return app(CatalogSafePartialImport::class)->start($run);
        }

        return DB::transaction(function () use ($run): ImportRun {
            // Same lock order as row import: catalogue singleton, then the owning run.
            app(CatalogPriceGuard::class)->assertWritable();
            $run = ImportRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            $run->refresh();

            if ($run->status === ImportRunStatus::Paused) {
                if (($run->prepared_rows['paused_from_status'] ?? null) === ImportRunStatus::ProcessingImages->value
                    || ($run->processed_rows >= $run->total_rows && $run->hasPendingImages())) {
                    $run->forceFill([
                        'status' => ImportRunStatus::ProcessingImages,
                        'heartbeat_at' => now(),
                    ])->save();
                } else {
                    $run->forceFill([
                        'status' => ImportRunStatus::RunningRows,
                        'started_at' => $run->started_at ?? now(),
                        'finished_at' => null,
                        'heartbeat_at' => now(),
                    ])->save();
                }

                $this->logger->info($run->fresh(), 'Импорт продолжен');
                if ($run->status === ImportRunStatus::ProcessingImages) {
                    if (($run->queued_vehicle_image_keys ?? []) !== [] || $run->logs()->whereNotNull('context->image_task')->exists()) {
                        app(ImportImageRecovery::class)->recover($run);
                    } else {
                        $this->finishImagesIfComplete($run);
                    }
                }
            }

            return $run->refresh();
        });
    }

    public function cancel(ImportRun $run): ImportRun
    {
        if ($run->import_mode === 'safe_partial') {
            return app(CatalogSafePartialImport::class)->cancel($run);
        }

        return DB::transaction(function () use ($run): ImportRun {
            $run = ImportRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if (! $run->isTerminal()) {
                $run->forceFill([
                    'status' => ImportRunStatus::Canceled,
                    'finished_at' => now(),
                    'heartbeat_at' => now(),
                ])->save();

                $this->logger->warning($run, 'Импорт отменён пользователем');
            }

            return $run->refresh();
        });
    }

    public function markRowsDone(ImportRun $run): ImportRun
    {
        return DB::transaction(function () use ($run): ImportRun {
            $run = ImportRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            $run->refresh();

            if ($run->isTerminal() || $run->status === ImportRunStatus::Paused) {
                return $run;
            }

            $run->forceFill([
                'processed_rows' => $run->total_rows,
                'current_row' => $run->total_rows,
                'status' => $run->hasPendingImages() ? ImportRunStatus::ProcessingImages : ImportRunStatus::Done,
                'finished_at' => $run->hasPendingImages() ? null : now(),
                'heartbeat_at' => now(),
            ])->save();

            return $run->refresh();
        });
    }

    public function markDone(ImportRun $run): ImportRun
    {
        return DB::transaction(function () use ($run): ImportRun {
            $run = ImportRun::whereKey($run->id)->lockForUpdate()->firstOrFail();

            if ($run->isTerminal()) {
                return $run;
            }

            $run->forceFill([
                'status' => ImportRunStatus::Done,
                'finished_at' => now(),
                'heartbeat_at' => now(),
            ])->save();

            return $run->refresh();
        });
    }

    public function fail(ImportRun $run, string $error): ImportRun
    {
        return DB::transaction(function () use ($run, $error): ImportRun {
            $run = ImportRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($run->isTerminal()) {
                return $run;
            }
            $run->forceFill([
                'status' => ImportRunStatus::Failed,
                'last_error' => $error,
                'finished_at' => now(),
                'heartbeat_at' => now(),
            ])->save();

            $this->logger->error($run, 'Импорт завершился ошибкой', ['error' => $error]);

            return $run->refresh();
        });
    }

    public function failFromRowErrors(ImportRun $run): ImportRun
    {
        return DB::transaction(function () use ($run): ImportRun {
            $run = ImportRun::whereKey($run->id)->lockForUpdate()->firstOrFail();

            if ($run->isTerminal()) {
                return $run;
            }

            $latest = $run->logs()
                ->where('level', ImportLogLevel::Error->value)
                ->latest('id')
                ->first();
            $lastRowError = is_array($latest?->context)
                ? trim((string) ($latest->context['error'] ?? ''))
                : '';
            $error = 'Импорт завершён с ошибками строк: '.$run->errors_count.'.';

            if ($lastRowError !== '') {
                $error .= ' Последняя ошибка: '.$lastRowError;
            }

            $run->forceFill([
                'status' => ImportRunStatus::Failed,
                'last_error' => $error,
                'finished_at' => now(),
                'heartbeat_at' => now(),
            ])->save();

            // Row-level errors have already been counted/logged. Do not add one
            // synthetic error to errors_count just for the terminal transition.
            $this->logger->info($run, 'Импорт завершён с ошибками строк', [
                'errors_count' => $run->errors_count,
                'last_error' => $lastRowError !== '' ? $lastRowError : null,
            ]);

            return $run->refresh();
        });
    }

    public function heartbeat(ImportRun $run): ImportRun
    {
        $run->forceFill(['heartbeat_at' => now()])->save();

        return $run->refresh();
    }

    public function updateRowsProgress(ImportRun $run, int $currentRow): ImportRun
    {
        $run->refresh();
        $currentRow = min($run->total_rows, max($run->current_row, $currentRow));

        $run->forceFill([
            'processed_rows' => max($run->processed_rows, $currentRow),
            'current_row' => $currentRow,
            'heartbeat_at' => now(),
        ])->save();

        return $run->refresh();
    }

    public function imageQueued(ImportRun $run, int $count = 1): void
    {
        $this->stats->increment($run, 'queued_images', $count);
    }

    public function imageProcessed(ImportRun $run): ImportRun
    {
        $run->refresh();

        if ($run->isTerminal()) {
            return $run;
        }

        $this->stats->increment($run, 'processed_images');

        return $this->finishImagesIfComplete($run);
    }

    public function imageFailed(ImportRun $run): ImportRun
    {
        $run->refresh();

        if ($run->isTerminal()) {
            return $run;
        }

        $this->stats->increment($run, 'failed_images');

        return $this->finishImagesIfComplete($run);
    }

    public function finishImagesIfComplete(ImportRun $run): ImportRun
    {
        return DB::transaction(function () use ($run): ImportRun {
            $run = ImportRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            $run->refresh();

            if ($run->status === ImportRunStatus::ProcessingImages && $run->imagesFinished()) {
                $this->logger->info($run, 'Обработка изображений завершена', [
                    'processed_images' => $run->processed_images,
                    'failed_images' => $run->failed_images,
                    'queued_images' => $run->queued_images,
                ]);

                return $this->markDone($run);
            }

            $run->forceFill(['heartbeat_at' => now()])->save();

            return $run->refresh();
        });
    }
}
