<?php

namespace App\Jobs\Middleware;

use Closure;
use RuntimeException;

/** Serialized with the command, including when a long-lived worker cached the old job class. */
final class VerifyRecoveredCatalogWorker
{
    public function handle(object $job, Closure $next): mixed
    {
        if (! method_exists($job, 'recoveryProtocol') || $job->recoveryProtocol() !== 1) {
            throw new RuntimeException('Worker imports использует старый код. Загрузите код восстановления в worker; строки не выполнялись.');
        }

        return $next($job);
    }
}
