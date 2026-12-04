# Production ImportRun #9 — proposed recovery, NOT executed

This is an operator plan for approval after installation of the fix. It authorizes no production SQL changes, retries, imports or deployment by itself. Preserve the failed job, uploaded files and `.rows.jsonl`; do not reuse #9 as a fresh run.

1. Through the normal approved release process install the reviewed fix and gracefully reload workers. Keep timeout=600/retry_after=660; do not use a queue-wide restart/retry/clear as recovery. Verify the worker is using the new code. Take the normal backup and retain release/queue logs.
2. Read-only inventory: confirm #9 is the intended FULL/catalogue run; status running_rows, initialized_at NULL, total/current/processed rows zero. Inspect snapshot header/items, source hashes and consent/review, import logs and any products/variants referencing #9. Confirm there is no evidence of applied rows, snapshots, configuration publication or an active transaction/worker. If any evidence disagrees with the reported facts, stop and investigate; do not zero counters or remove snapshots.
3. Read-only inspect the imports database queue including reserved/delayed records, worker processes/logs, other active imports and failed job payload/exception. Never remove/retry the failed job. Wait out the configured queue reservation and startup grace; absence from the unreserved queue alone is insufficient.
4. Run only the read-only command on the installed release:

   ```sh
   php artisan catalog-import:recover-starts 9
   ```

   Require exactly `{"run_id":9,"result":"stale_start"}` and the independent checks above. `live_or_recent`, `queued_or_unknown`, `unknown_queue`, no output or any unexpected result means STOP. The command locks only while inspecting; it does not change status or catalogue. Unknown/encrypted payloads prevent a proof of absence. It is safe to repeat the inspection.
5. Present inventory/backup reference, command output and proposed single status transition to the owner for explicit approval. Only after that separate approval may the operator run:

   ```sh
   php artisan catalog-import:recover-starts 9 --apply
   ```

   It rechecks all conditions atomically and marks only a proven abandoned, uninitialized FULL/excel run failed with an audit log. It does not resume rows, modify catalogue/configurations, enqueue a job or delete a failed job. Require `failed_stale_start`, then verify status/error/log and unchanged catalogue/counters. No direct production SQL UPDATE is proposed.
6. Create a **new** import through the existing UI with the verified XLSX+CSV, generate a fresh preview against the current catalogue and review all vehicle decisions/configurations/archive restrictions. Do not reuse #9's previous review or prepared rows. A new FULL start requires its own explicit operator confirmation. No new FULL import is requested or performed by this work.
7. During an approved new start, observe aggregate `catalog_import.phase.started` / `catalog_import.phase` logs by run_id. Verify initialized_at/counters and exactly one first chunk after commit. If a current worker is active, never mark it stale from UI percentage alone. On error preserve evidence and investigate; no queue:retry all, queue clearing, failed_jobs removal, catalogue reset or manual counter repair.

If initialized_at is non-null or processing has begun at any point, this startup-recovery mechanism must refuse the run. Use the existing pause/control architecture and a separately reviewed recovery analysis instead.

There is intentionally no scheduled `--apply`: all historical production mutation remains behind the explicit per-run approval in step 5.
