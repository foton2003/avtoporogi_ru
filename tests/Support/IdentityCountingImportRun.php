<?php

namespace Tests\Support;

use App\Models\ImportRun;

/** Count historical-filter calls without adding instrumentation to the importer. */
class IdentityCountingImportRun extends ImportRun
{
    protected $table = 'import_runs';

    public int $historicalChecks = 0;

    public function usesPairedPlan(): bool
    {
        $this->historicalChecks++;

        return parent::usesPairedPlan();
    }
}
