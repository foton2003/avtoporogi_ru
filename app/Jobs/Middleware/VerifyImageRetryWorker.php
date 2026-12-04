<?php

namespace App\Jobs\Middleware;

use App\Services\Import\ImportImageDownloader;
use App\Services\Import\ImportImageTasks;
use Closure;
use RuntimeException;

/** Serialized in retry payloads so a long-lived worker cannot run the old unsafe handler. */
final class VerifyImageRetryWorker
{
    public function handle(object $job, Closure $next): mixed
    {
        if (! method_exists($job, 'imageRetryProtocol') || $job->imageRetryProtocol() !== 1
            || ! method_exists(ImportImageTasks::class, 'imageRetryProtocol') || ImportImageTasks::imageRetryProtocol() !== 1
            || ! method_exists(ImportImageDownloader::class, 'imageRetryProtocol') || ImportImageDownloader::imageRetryProtocol() !== 1) {
            throw new RuntimeException('Worker изображений использует старый код. Требуется загрузить код подтверждённых повторов; загрузка не выполнялась.');
        }

        return $next($job);
    }
}
