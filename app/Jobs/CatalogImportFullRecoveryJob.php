<?php

namespace App\Jobs;

use App\Models\ImportLog;
use App\Services\Import\CatalogImportCanceledFullRecovery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

class CatalogImportFullRecoveryJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $timeout = 600;

    public int $tries = 3;

    public function __construct(public int $requestId) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping('full-recovery-request:'.$this->requestId))->releaseAfter(15)->expireAfter(630)];
    }

    public function handle(CatalogImportCanceledFullRecovery $recovery): void
    {
        $recovery->workRequest($this->requestId);
    }

    public function failed(?Throwable $exception): void
    {
        $log = ImportLog::find($this->requestId);
        if ($log !== null && ! in_array($log->context['full_recovery_request']['state'] ?? null, ['completed', 'rejected'], true)) {
            $context = $log->context;
            $context['full_recovery_request']['state'] = 'rejected';
            $context['full_recovery_request']['error'] = $exception?->getMessage() ?? 'Worker проверки остановлен';
            $log->update(['context' => $context, 'level' => 'error', 'message' => 'Фоновая проверка FULL прервана; требуется повторное административное действие']);
        }
    }
}
