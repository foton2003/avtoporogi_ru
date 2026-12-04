<?php

namespace Tests\Support;

use App\Models\ImportRun;
use Illuminate\Database\Eloquent\Casts\Attribute;

/** Benchmark control: retain the original native array cast without read caching. */
class IdentityArrayCastImportRun extends ImportRun
{
    protected $table = 'import_runs';

    protected function preparedRows(): Attribute
    {
        return Attribute::make();
    }
}
