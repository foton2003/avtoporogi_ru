<?php

namespace App\Services\Import;

use Illuminate\Support\Facades\Log;

/** One aggregate record per phase, never per product or SQL statement. */
final class CatalogImportTiming
{
    public static ?string $stage = null;

    public static ?int $runId = null;

    public static function measure(string $stage, callable $work, array $context = []): mixed
    {
        $context += ['run_id' => self::$runId];
        Log::info('catalog_import.phase.started', $context + ['stage' => $stage, 'memory_mb' => round(memory_get_usage(true) / 1048576, 1)]);
        $previous = self::$stage;
        self::$stage = $stage;
        $started = hrtime(true);
        $memory = memory_get_usage(true);
        try {
            return $work();
        } finally {
            self::$stage = $previous;
            Log::info('catalog_import.phase', $context + ['stage' => $stage,
                'seconds' => round((hrtime(true) - $started) / 1e9, 4),
                'memory_mb' => round(memory_get_usage(true) / 1048576, 1),
                'memory_delta_mb' => round((memory_get_usage(true) - $memory) / 1048576, 1),
                'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1)]);
        }
    }
}
