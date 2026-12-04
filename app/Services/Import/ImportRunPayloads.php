<?php

namespace App\Services\Import;

use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Cold data stays in the database so archive guards see the same committed plan. */
final class ImportRunPayloads
{
    public const FIELDS = ['prepared_rows', 'configuration_review', 'queued_vehicle_image_keys'];

    /** Raw SQL writers must obey the same parent lock as the former in-row JSON. */
    public function installParentGuards(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return; // SQLite serializes writers at database level.
        }
        foreach (['UPDATE', 'DELETE'] as $event) {
            $name = 'irp_parent_'.strtolower($event);
            if (DB::table('information_schema.triggers')->where('trigger_schema', DB::connection()->getDatabaseName())
                ->where('trigger_name', $name)->exists()) {
                continue;
            }
            DB::unprepared("CREATE TRIGGER $name BEFORE $event ON import_run_payloads FOR EACH ROW BEGIN
                DECLARE parent_id BIGINT;
                SELECT id INTO parent_id FROM import_runs WHERE id=OLD.import_run_id FOR UPDATE;
            END");
        }
    }

    public function read(int $runId, string $field): ?array
    {
        $row = DB::table('import_run_payloads')->where('import_run_id', $runId)->where('field', $field)->first();
        if (! $row) {
            return null;
        }
        if (! hash_equals($row->sha256, hash('sha256', $row->payload))) {
            throw new RuntimeException('Нарушена целостность данных плана импорта.');
        }

        $value = Json::decode($row->payload, true);
        if (! is_array($value)) {
            throw new RuntimeException('Invalid import plan JSON');
        }

        return $value;
    }

    public function write(int $runId, string $field, ?string $payload): void
    {
        if (! in_array($field, self::FIELDS, true)) {
            throw new RuntimeException('Unknown import payload');
        }
        if ($payload === null) {
            DB::table('import_run_payloads')->where('import_run_id', $runId)->where('field', $field)->delete();

            return;
        }
        // Store text, not native JSON: MySQL's JSON reserialization must not alter the checksum bytes.
        if (! is_array(json_decode($payload, true, flags: JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Import payload must be an array or object');
        }
        DB::table('import_run_payloads')->upsert([['import_run_id' => $runId, 'field' => $field,
            'payload' => $payload, 'sha256' => hash('sha256', $payload)]], ['import_run_id', 'field'], ['payload', 'sha256']);
        $stored = DB::table('import_run_payloads')->where('import_run_id', $runId)->where('field', $field)->first();
        if (! $stored || ! hash_equals(hash('sha256', $payload), $stored->sha256)
            || ! hash_equals($stored->sha256, hash('sha256', $stored->payload))) {
            throw new RuntimeException('Import payload verification failed');
        }
    }

    /** Explicit per-run conversion, serialized with all status/row/image writers. No automatic resume. */
    public function migrate(int $runId, bool $restore = false): void
    {
        DB::transaction(function () use ($runId, $restore): void {
            $row = DB::table('import_runs')->where('id', $runId)->lockForUpdate()->first();
            if (! $row) {
                throw new RuntimeException('Import run not found');
            }
            $updates = [];
            foreach (self::FIELDS as $field) {
                if ($restore) {
                    $value = $this->read($runId, $field);
                    if ($row->$field === null && $value !== null) {
                        $updates[$field] = json_encode($value, JSON_THROW_ON_ERROR);
                    }
                } elseif ($row->$field !== null) {
                    $this->write($runId, $field, $row->$field);
                    $updates[$field] = null;
                }
            }
            if ($updates !== []) {
                DB::table('import_runs')->where('id', $runId)->update($updates);
            }
        });
    }
}
