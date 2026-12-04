<?php

namespace Tests\Support;

use App\Jobs\CatalogImportPreviewJob;
use App\Models\CatalogImportPreview;
use App\Models\ImportRun;

final class PreparedCatalogPreview
{
    /** Tests execute the real queued handler explicitly; HTTP actions must only enqueue it. */
    public static function finish(ImportRun $run, bool $confirmation = false): void
    {
        $p = CatalogImportPreview::where('import_run_id', $run->id)->firstOrFail();
        app()->call([new CatalogImportPreviewJob($p->id, $p->revision, $confirmation), 'handle']);
    }
}
