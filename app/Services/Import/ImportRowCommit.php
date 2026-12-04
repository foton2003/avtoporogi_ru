<?php

namespace App\Services\Import;

use App\Models\ImportRun;
use App\Services\Catalog\CatalogPriceGuard;
use App\Services\ImportLogger;
use Illuminate\Support\Facades\DB;

/** A durable receipt shares the row transaction with catalogue changes, logs and counters. */
final class ImportRowCommit
{
    public function run(ImportRun $run, int $offset, string $outcome, callable $work): bool
    {
        return DB::transaction(function () use ($run, $offset, $outcome, $work): bool {
            app(CatalogPriceGuard::class)->assertWritable();
            $locked = ImportRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if (! $locked->status?->isRowsRunning()) {
                return false;
            }
            if (DB::table('import_row_receipts')->where('import_run_id', $run->id)->where('row_offset', $offset)->exists()) {
                return true;
            }
            app(ImportLogger::class)->batch($locked, $work);
            DB::table('import_row_receipts')->insert(['import_run_id' => $run->id, 'row_offset' => $offset, 'outcome' => $outcome]);

            return true;
        });
    }
}
