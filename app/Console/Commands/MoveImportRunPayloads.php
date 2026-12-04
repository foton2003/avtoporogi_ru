<?php

namespace App\Console\Commands;

use App\Services\Import\ImportRunPayloads;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MoveImportRunPayloads extends Command
{
    protected $signature = 'catalog-import:payloads {run : One run ID} {--apply : Verify and move legacy JSON} {--restore : Restore legacy columns for code rollback}';

    protected $description = 'Inspect cold payload sizes; explicit per-run apply, no job/status/catalogue changes';

    public function handle(ImportRunPayloads $payloads): int
    {
        $id = (int) $this->argument('run');
        $run = DB::table('import_runs')->where('id', $id)->first();
        if (! $run) {
            $this->error('Import run not found');

            return self::FAILURE;
        }
        if ($this->option('restore') && ! $this->option('apply')) {
            $this->error('--restore requires --apply');

            return self::FAILURE;
        }
        if ($this->option('apply')) {
            $payloads->migrate($id, (bool) $this->option('restore'));
        }
        $row = DB::table('import_runs')->where('id', $id)->first();
        foreach (ImportRunPayloads::FIELDS as $field) {
            $value = $payloads->read($id, $field);
            $this->line(json_encode(['run_id' => $id, 'field' => $field, 'legacy_bytes' => strlen($row->$field ?? ''),
                'payload_bytes' => $value === null ? 0 : strlen(json_encode($value, JSON_THROW_ON_ERROR)),
                'payload_sha256' => DB::table('import_run_payloads')->where('import_run_id', $id)->where('field', $field)->value('sha256')]));
        }

        return self::SUCCESS;
    }
}
