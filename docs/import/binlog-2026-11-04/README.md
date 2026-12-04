# Import binlog amplification — local audit and fix (2026-11-04)

Base: `b921ed8` (merged FULL-start PR #11), isolated branch `fix/import-binlog-amplification`. Earlier changes/deployments and dirty original worktree are preserved. No production connection, worker, import #10 mutation, deployment or binlog cleanup was performed.

**Final follow-up:** five real-source scenarios remain unverified; the historical image workbook pair is now verified in `FINAL-CHECKS.md`; see [exact tests and required files](REAL-FIXTURES.md). Passing synthetic/isolated checks do not mean the complete real-source regression set has passed.

## Root cause, verified before changing it

`ImportLogger::write()` inserted each problem into `import_logs`, then `ImportRunStats::increment()` executed `UPDATE import_runs SET errors_count = errors_count + 1, heartbeat_at = ?, updated_at = ? WHERE id = ?` (same for warnings). `incrementMany()` issued one UPDATE per counter. Status, image completion and progress also touched that same row.

The row carries megabytes of `prepared_rows` and `configuration_review`. ROW/FULL logs the entire before **and** after row images even when only a counter changes. Consequently a ~7.2 MB row produces ~14.4 MB per counter event. This is independent of whether Laravel sends the JSON in its UPDATE SQL. Disk/permissions errors increased the number of these updates; they are a trigger for the amplification, not its architectural cause.

Measured on a new dedicated local MySQL **8.4.10** container (available local image; production reported 8.4.11), `log_bin=ON`, `binlog_format=ROW`, `binlog_row_image=FULL`, `binlog_transaction_compression=OFF`. No global/session binlog changes or disabling of logging. Synthetic JSON padding: 5,400,000 + 1,800,000 characters plus JSON wrappers. Both runs preserve **839 errors + 1688 warnings = 2527 detailed log records**. Binlog size is the difference of the sum of `SHOW BINARY LOGS.File_size` immediately around the logging workload, including rotation overhead. Setup/migrations/source payload writes are outside that interval. This is an actual measurement, not extrapolation.

| Logging workload | Baseline | Cold storage only, unbatched | Cold storage + batches of 20 |
|---|---:|---:|---:|
| Binlog delta, bytes | 36,392,847,241 | 3,010,241 | 413,441 |
| SQL events (includes measurement/final reads) | 5,058 | 5,058 | 258 |
| Counter UPDATE statements | 2,527 | 2,527 | 127 |
| Log INSERT statements | 2,527 | 2,527 | 127 |
| Wall seconds | 1006.547 | 30.993 | 2.295 |
| PHP peak allocated bytes | 89,853,952 | 57,147,392 | 57,147,392 |

For this exact workload, cold storage alone reduces binlog by ~12,090×; batching additionally brings total reduction to ~88,024×. Batch size is controlled in this benchmark to isolate its effect. Real row batches contain the events produced by that row (flush threshold 50), rather than artificially grouping unrelated rows. Time is a single local run with other local verification activity and IO; it is not a production throughput guarantee. Product/variant DML still legitimately generates ROW binlog. Source JSON writes/backfill still cost bytes once; those are not claimed to disappear.

The physical `Update_rows` event for one counter changed from **14,400,692 bytes to 550 bytes**, verified with MySQL `SHOW BINLOG EVENTS` (table map IDs and exact position differences in `row-image-proof.json`).

Measurement interval isolation was checked from every binlog event in the unbatched/final-batched ranges: exactly 2527/127 transactions, only this fixture's log/run table maps, no foreign writes (`measurement-isolation.json`).

Raw `before.json`, `after-unbatched.json`, `after-final.json` include exact SQL, server settings, retained local fixture schema, counts, time, memory and binlog positions/sizes. The baseline generated ~36 GB locally; test binlogs were retained, not purged.

## Complete audit and storage choice

Reviewed ImportRun, ImportStatusService, ImportRunStats, ImportLogger, FULL start/chunk, ImportProductFactory, CatalogImportSnapshot, database guards, canceled-FULL recovery, Filament page, report exporter, all migrations and import tests. Text inventories before/after are committed alongside this report.

Eloquent consumers include start consent/binding, identity baselines, FULL scope/seals, row processing, matrix installation, snapshot record/finalize, vehicle pruning, safe_partial, CSV-only progress, pause/resume, canceled recovery, first-chunk continuation, reports and UI. Two raw business readers were found in `CatalogPublicationPolicy` and `PreparesStructuralArchive`; they now use checked model access. The startup SQL JSON-path predicate is replaced with model access. The product archive trigger reads FULL proof/nonce directly, so it explicitly resolves legacy JSON **or** the new database payload. No JSON columns are dropped; there are no dangling references to removed columns.

Chosen storage: database table `import_run_payloads`, one row per `(import_run_id, field)`, LONGTEXT exact JSON bytes + SHA256, FK with cascade from run. It contains `prepared_rows`, `configuration_review`, and the potentially growing `queued_vehicle_image_keys` independently, so updating image reservations does not rewrite the plan/review. Small, frequently read detail-column metadata remains on `import_runs`; existing bulk historical type-alias reads retain their query shape. No new external store/service or dependencies.

The existing property API remains: arrays, explicit null, JSON-path assignment, refresh and serialization. Reads prefer a non-null legacy column, otherwise validate cold payload checksum and decode once per model value. New model writes store and read back verified payload bytes within the parent transaction, then clear the legacy value. Counter/status-only writes never rewrite cold data. The search observer checks the status transition before loading plan data; it does not hydrate the cold plan for a heartbeat.

## Migration and backward compatibility

`2026_11_04_000100_separate_import_run_payloads` is additive, repeatable, and replaces only the product UPDATE archive trigger with version v4. Install v4 before removing v3; a crash may temporarily over-restrict archival, never leave protection absent. The complete 54 `cip_*` catalogue guards remain. Two additional MySQL `irp_parent_*` guards serialize raw payload UPDATE/DELETE with the parent run lock; FK checks serialize INSERT. This preserves the former in-row JSON locking semantics even for direct SQL. SQLite already serializes writers at database level. v4 resolves `COALESCE(legacy, cold)` and also requires zero row errors. Existing proof/nonce/identity/status/presence comparisons remain intact.

**Schema migration does not bulk-convert historical or active runs.** Unconverted legacy runs continue to read correctly, but counter updates would still amplify their legacy JSON. They must be explicitly converted and verified before enabling their consumers. Inspection is read-only:

```sh
php artisan catalog-import:payloads RUN_ID
```

Per-run conversion is an operator action after approval, not a resume:

```sh
php artisan catalog-import:payloads RUN_ID --apply
```

It locks the run, copies all legacy cold fields, verifies persisted checksums/JSON, then clears those legacy fields in one UPDATE, in the same transaction. Failure rolls back and leaves the original source intact. Repeated application is safe; it never changes status/counters/consent, snapshots, catalogue or jobs. No hardcoded run IDs in implementation.

Rollback: stop import consumers/metadata writers first, restore native legacy JSON before switching to old code:

```sh
php artisan catalog-import:payloads RUN_ID --apply --restore
```

The migration `down()` restores all payload-bearing runs in bounded batches/per-run transactions. It retains additive tables. After all legacy values have been restored and verified, it installs the corrected archive predicate under the previous-release name `archive_v3` BEFORE dropping `archive_v4`. Failure during restoration leaves v4 active; failure after installing v3 leaves both guards active. The previous release b921ed8 recognizes v3. Repeatable rollback/reapply is tested. Cleanup/dropping retained tables is a separate future decision. Reverting code without first restoring payloads is unsafe for old readers. Restoration reintroduces amplification, so consumers stay stopped during rollback.

`2026_11_04_000200_create_import_row_receipts` adds a durable primary key `(import_run_id,row_offset)` and outcome. Down retains receipts for safe roll-forward; they are not deleted by this task.

## Atomic events, rows, retries and images

`ImportRunStats::incrementMany()` now emits one whitelist-validated atomic additive UPDATE for all deltas. A transaction-local batch collects deltas for one row, flushes once and always clears memory in `finally`. Nothing is buffered across jobs/rows. No read-modify-write arithmetic can overwrite concurrent image increments.

`ImportLogger::batch()` inserts detailed logs in groups of at most 50 / approximately 256 KiB inside that same transaction. Ordinary returned models in a batch are provisional/unsaved. Protocol/outbox `image_task` records use `durableInfo()`: pending ordinary logs are flushed first and the task is inserted immediately in the same row transaction, so duplicate checks and subsequent task updates can see it. Batch completion is acknowledged only after successful transaction return. Terminal failure/cancellation and their counted problem logs also commit together; the final archive-skipped warning and failed row status are one transaction. Failure-injection tests verify that a counter-statement failure rolls the status back too. Outside batching, each log and its error/warning increment are now one transaction too; a failed counter write cannot leave an uncounted committed problem log.

`ImportRowCommit` uses the existing catalogue guard → run-row lock order, checks state, skips an existing receipt, applies the row + logs + deltas + receipt atomically. Row errors roll back the attempted product changes and use a separate atomic error-log/counter/receipt transaction. After a hard kill, either the row rolls back completely or its receipt prevents replay even if the 20-row UI checkpoint was not saved. Checkpoints remain monotonic; replay skips receipts and advances them. Pause/terminal state is rechecked under lock per row. Existing image task journal/result/epoch idempotency remains authoritative. New vehicle registrations no longer append to the redundant growing legacy keys JSON; legacy reservations remain readable and are adopted without duplicate count/dispatch.

The same atomic row still contains existing product/variant/fitment/image registration/snapshot logic. No price/type/vehicle/archive policy was replaced. FULL errors are visible before finalization: errors > 0 means failed, archive_skipped=row_errors, zero archive publication. SQL backstop also refuses a protected archive capability when the run has errors.

Receipts cannot retroactively describe uncheckpointed rows committed by an **old** worker before this release. Historical resume needs an audit of that window; no blind receipt backfill or replay is implemented. See the separate #10 strategy.

## Persistent default image permissions

`ImportMediaDirectory` prepares/checks only `public/catalog` and `public/catalog/defaults`. A root invocation assigns these two directories to uid/gid 33:33 with mode 02775; no recursive chown or chmod 777. Non-root workers verify writability. `DefaultProductImageService` checks before tempnam, preventing fallback to an unrelated system temp directory. Existing atomic hard-link publication is retained. An import chunk preflights directories before row processing and fails once if deployment permissions are wrong, rather than producing hundreds of per-row tempnam errors.

Deployment preflight command (root prepare, then verify as www-data): `php artisan media:prepare-import-directories`. Production deploy implementation is outside this repository; insert this narrow preflight into the approved release procedure before restarting consumers. It has not been run on production. Root/non-root local permission evidence is in the accompanying validation record. uid/gid 33:33 assumes the production container identity stated in the incident; different container identities require adjusting the operator ownership policy.

## Validation and remaining risks

Import regression copies use additive migrations on SQLite :memory: (never migrate:fresh); source fixture paths are pinned to repository paths. MySQL uses only explicitly whitelisted dedicated test hosts and owned generated schemas. Existing trigger-version assertions were updated to v4; two old startup fixtures now provide the actual file SHA256 required by the previously merged start fix.

No full production-data benchmark was run. Filesystem IO, concurrency and larger real logs will change times/bytes. Log batching is bounded by event count and encoded bytes; individual oversized detailed contexts retain existing single-record semantics. New row receipts add one small INSERT per completed row. Schema must be migrated before new code writes cold payloads. All old PHP/queue consumers must be stopped/reloaded before converting runs; mixed old/new readers after conversion are unsupported. Unknown external scripts that read raw legacy fields must use the compatibility model or resolve the payload table; the committed audit covers repository consumers, not untracked server scripts.

See [ROLLOUT-AND-RUN-10.md](ROLLOUT-AND-RUN-10.md) for the proposed production procedure, rollback and unfinished-run decision. No production action is authorized by the document itself.

### Final evidence

- `sqlite-all-import-verified.xml`: **713 passed, 29 skipped**, 9,548 assertions; every existing Feature/Import suite was run. Of those skips, all **23 MySQL-only cases** were exercised separately below. Six supplied-real-file tests remain unavailable because their external XLSX/CSV/binding fixtures were not supplied in the isolated worktree; synthetic parsing/shift/gallery regressions passed.
- `sqlite-unit-authorization.xml`: **50 passed**, 297 assertions (import cell/price units and Filament authorization matrix).
- MySQL existing-only cases: `mysql-inventory-barrier-verified.xml` **18 passed / 132 assertions**; `mysql-image-lifecycle.xml` **3 / 26**; `mysql-preview-queue.xml` **1 / 40**; `mysql-locks.xml` **1 / 9**. No checkout/order application code changed. The old inventory race helper could check SQL waits before its child PHP processes had started; the same failure was reproduced on unmodified backend `b921ed8` (`mysql-baseline-inventory.xml`). It now waits for both existing readiness signals and counts distinct waiting threads only in its owned schema. No assertion or production timeout was relaxed. The helper's table enumeration was also restricted to its owned schema, rather than scanning all local fixture schemas.
- New write safety: `mysql-write-safety-parent-guards.xml` **15 passed / 109 assertions**, plus `mysql-full-2119-release.xml` **1 / 20**. `mysql-parent-lock-final.xml` additionally asserts exact lock-timeout errors for raw payload UPDATE, DELETE **and INSERT** under the parent row lock.
- `mysql-catalog-guards-final.xml`: **11 passed / 93 assertions**, covering the authoritative FULL publication/archive paths, permanent protection capability and preservation. The 54 catalogue guards plus two parent metadata guards are recorded in `schema-guards.json`.
- `sqlite-metadata-batches-final.xml`: **12 passed** plus two MySQL-only skips at that stage; subsequent raw-lock case is MySQL-specific. Explicit null, JSON-path assignment, projection compatibility, migration repeat/rollback, unsupported/corrupt data refusal, commit failures and large context batching are covered. A real worker was SIGKILLed inside its row transaction and after commit; catalogue row + receipt + detailed log + counters rolled back together or survived once, respectively.
- Final atomic-status regressions: `sqlite-final-atomic-status.xml` **49 passed** (35 startup plus 14 write/status cases; three MySQL-specific cases skipped), `sqlite-terminal-fixed.xml` **3 passed / 27 assertions**, and `mysql-atomic-status-delivery.xml` **2 passed / 16 assertions**. The short failed-FULL case guards the terminal branch independently of the load test.
- Root/uid33 media checks: root-created directories are 33:33 / 02775; both a uid33 process and a root invocation create a uid33-owned PNG atomically (`media-permissions.json`).
- Pint and diff whitespace checks passed on the changed PHP sources. Final file inventory is in `CHANGED-FILES.txt`.

### FULL load with errors

A new run with 2,119 accepted rows, 2,119 existing products / 16,952 variants; first 839 row processors intentionally throw deterministic errors, the remaining 1,280 execute the real product processor. 1,688 deterministic row warnings are injected, in addition to three normal startup/archive diagnostics. This is fault injection, not an assertion that production's individual errors have the same cause. All 839 error contexts and 1,688 injected warnings were verified in the CSV export, including every physical row number and full error text. Exactly 2,119 durable receipts; processed_rows=2,119; errors_count=839; final status=failed; archived_products=0; archive_skip_reason=row_errors. No full catalogue snapshot publication takes place.

| Row processing + export (setup/preview/start excluded) | SQLite | MySQL ROW/FULL |
|---|---:|---:|
| SQL events | 73,271 | 70,712 |
| Wall seconds | 43.745 | 111.134 |
| PHP allocated peak bytes (includes warmed fixture allocations) | 177,209,344 | 175,112,192 |
| Binlog delta bytes | n/a | **9,881,108** |

Raw metrics: `full-2119-verified.json`, `mysql-full-2119-release.json`. Whole MySQL test including migrations, fixture, preview/confirmation/start took 229 seconds; that is not the measured row interval. No before FULL run of this size was executed; the measured before/after comparison is the identical 2,527-event logging workload above. No production speedup or complete real-catalogue binlog size is claimed.

### Reproduce locally

PHP 8.4 and existing Composer dependencies are required. The only MySQL hosts accepted by the fixture guard are explicitly dedicated local test containers; each suite creates an owned random schema. Do not point these configurations at an application database.

```sh
php vendor/bin/pest tests/Feature/Import/ImportRunWriteAmplificationTest.php
# The binlog config targets the explicitly named local ROW/FULL container only.
php vendor/bin/pest --configuration docs/import/binlog-2026-11-04/mysql.phpunit.xml tests/Feature/Import/ImportRunWriteAmplificationTest.php --exclude-group full_load
IMPORT_FULL_METRICS=/tmp/full-mysql.json php vendor/bin/pest --configuration docs/import/binlog-2026-11-04/mysql.phpunit.xml tests/Feature/Import/ImportRunWriteAmplificationTest.php --group full_load
python3 docs/import/binlog-2026-11-04/prepare-regressions.py /tmp/import-sqlite
php vendor/bin/pest /tmp/import-sqlite
python3 docs/import/binlog-2026-11-04/prepare-regressions.py /tmp/import-mysql /var/www/html mysql
# Run each generated MySQL file in a separate Pest process so committed race fixtures stay isolated.
php vendor/bin/pest --configuration docs/import/full-start-2026-11-03/mysql.phpunit.xml /tmp/import-mysql/CatalogProtectedInventoryMySqlTest.php
```

When generating host-side copies for a mounted container, pass its runtime project root as the second Python argument. `mysql-guards` mode adds the existing FULL-assortment suite with an outer rollback transaction for the non-DDL archive/publication subset. Source suites are not reset/destructively migrated by these verification copies. Vite-dependent UI suites use the existing read-only built assets.

The measured log workload uses `benchmark.php` inside the project container: APP_ENV=testing, BENCH_OUTPUT set to a local JSON path, BENCH_BATCH=1 for batches or omitted for the unbatched run. It creates only `dvashop_binlog_bench_*` in the hardcoded dedicated local server. The baseline was the same script without batching on detached backend b921ed8. Start the local MySQL with `--server-id=41104 --log-bin=binlog --binlog-format=ROW --binlog-row-image=FULL --binlog-transaction-compression=OFF --max-binlog-size=67108864 --max-allowed-packet=67108864`; never apply these fixture commands to production. No measured binlogs or prior user reports were removed.


## Review follow-up to a7f6753 (PR #12)

The approved cold-payload/row-receipt architecture is retained. The follow-up fixes rollback trigger naming, synchronous visibility of protocol logs inside a row batch, and locked reads before cancel/fail terminal transitions. The eight initial regression cases failed on the reviewed code (`review-reproduced.xml`): two image-registration cases and six stale-object transitions.

`cancel()` and `fail()` now read the run with `lockForUpdate()` before checking transition eligibility. Terminal states are preserved; status and counted problem log remain in the same transaction. Six MySQL cases use a second PHP process/connection and `performance_schema.data_lock_waits` to verify it actually waits behind the winning writer before reading the committed Done/Failed/Canceled state.

`durableInfo()` writes `image_task` synchronously inside the owning row transaction, flushing earlier ordinary buffered logs to preserve journal order. A duplicate product/vehicle key in one `ImportRowCommit` now finds the first task, keeps one queued counter and one task log, and can finish processing_images. Row rollback removes the task/counter together. The SIGKILL test includes the actual local database queue outbox, not just a mocked dispatch.

New vehicle registrations use that existing durable task as their reservation. They no longer grow `queued_vehicle_image_keys` on each image. The historical list and legacy reserve API are retained; old reservations are adopted without a second count or dispatch, and recovery continues to read both sources. No new table/index/service was introduced for this correction.

Rollback restores verified legacy values while v4 still protects the database, creates the corrected guard under the compatible v3 name, then drops v4. A corrupt payload aborts before guard removal. Reapplying the migration creates v4 before removing v3. Previous-release compatibility is tested by booting the actual b921ed8 application in another PHP process, checking reflected class paths and the old guard source SHA256, and running FULL start/chunks through protected explicit-absence archiving. Mount a clean b921ed8 checkout at `/legacy` (or set `PREVIOUS_RELEASE_ROOT`) plus the existing vendor directory there; use only the dedicated MySQL test configuration:

```sh
PREVIOUS_RELEASE_ROOT=/legacy php vendor/bin/pest -c docs/import/full-start-2026-11-03/mysql.phpunit.xml tests/Feature/Import/PreviousReleaseRollbackTest.php
```

Image registration measurements use `image-registration-benchmark.php` on detached a7f6753 and the follow-up code, for REGISTRATIONS=2000 and 10000. Each run has its own schema, a single sequential stream of unique synthetic vehicle IDs/URLs, real `enqueue()`/journal/counter/payload SQL and Queue::fake() (no downloads/worker/queue insertion). Setup and migrations are excluded from the measured interval. The dedicated binlog server runs these intervals sequentially; functional tests use the other MySQL container. Raw settings/counts/time/memory/binlog deltas are in `images-{before,after}-{2000,10000}.json`. Historical cold-key rows still cost bytes if explicitly rewritten through the legacy reservation API; current producers exclusively call queue()/enqueue().

Final follow-up results, 2000/10000 registration measurements, SQL/time/memory, previous-release verification and exact test totals: [REVIEW-RESULTS.md](REVIEW-RESULTS.md). The current follow-up file list is [REVIEW-CHANGED-FILES.txt](REVIEW-CHANGED-FILES.txt); CHANGED-FILES.txt describes the original implementation.
