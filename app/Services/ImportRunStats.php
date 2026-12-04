<?php

namespace App\Services;

use App\Models\ImportRun;
use Illuminate\Support\Facades\DB;

class ImportRunStats
{
    public const COUNTERS = [
        'created_makes',
        'updated_makes',
        'created_models',
        'updated_models',
        'created_generations',
        'updated_generations',
        'created_categories',
        'updated_categories',
        'created_products',
        'updated_products',
        'archived_products',
        'queued_images',
        'processed_images',
        'failed_images',
        'warnings_count',
        'errors_count',
    ];

    private ?array $pending = null;

    /** The callback, its logs and counter deltas commit or roll back together. Never buffer across rows/jobs. */
    public function batch(ImportRun $run, callable $work): mixed
    {
        if ($this->pending !== null) {
            return $work();
        }

        return DB::transaction(function () use ($work): mixed {
            $this->pending = [];
            try {
                $result = $work();
                foreach ($this->pending as $id => $counters) {
                    $this->apply($id, $counters);
                }

                return $result;
            } finally {
                $this->pending = null;
            }
        });
    }

    public function increment(ImportRun $run, string $counter, int $by = 1): void
    {
        $this->incrementMany($run, [$counter => $by]);
    }

    /** @param array<string, int> $counters */
    public function incrementMany(ImportRun $run, array $counters): void
    {
        $accepted = [];
        foreach ($counters as $counter => $by) {
            if ((int) $by > 0 && in_array($counter, self::COUNTERS, true)) {
                $accepted[$counter] = (int) $by;
            }
        }
        if ($this->pending !== null) {
            foreach ($accepted as $counter => $by) {
                $this->pending[$run->id][$counter] = ($this->pending[$run->id][$counter] ?? 0) + $by;
            }
        } else {
            $this->apply($run->id, $accepted);
        }
    }

    private function apply(int $id, array $counters): void
    {
        if ($counters === []) {
            return;
        }
        $updates = ['heartbeat_at' => now(), 'updated_at' => now()];
        foreach ($counters as $counter => $by) {
            $updates[$counter] = DB::raw('COALESCE('.$counter.',0)+'.(int) $by);
        }
        ImportRun::whereKey($id)->update($updates);
    }
}
