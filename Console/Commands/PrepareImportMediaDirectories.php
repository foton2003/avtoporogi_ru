<?php

namespace App\Console\Commands;

use App\Services\Media\ImportMediaDirectory;
use Illuminate\Console\Command;

class PrepareImportMediaDirectories extends Command
{
    protected $signature = 'media:prepare-import-directories';

    protected $description = 'Prepare only persistent catalogue/default image directories for www-data';

    public function handle(ImportMediaDirectory $directories): int
    {
        $directories->prepare();
        $this->info('Import image directories are writable.');

        return self::SUCCESS;
    }
}
