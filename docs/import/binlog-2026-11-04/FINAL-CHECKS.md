# PR #12 — final terminal transitions and historical XLSX checks

Follow-up to b7cbcbe. Only `ImportStatusService::markDone()` and `failFromRowErrors()` application behavior changes: each uses a transaction and a locking current-row read before checking `isTerminal()`. A committed Done, Failed or Canceled returns without changing the row, timestamps, error text, counters or journal. Row-error failure retains the existing informational completion log and does not count an extra error.

The existing stale-object matrix now covers all four terminal methods (12 cases). The two-connection MySQL matrix covers all four competing methods against winning markDone(), fail(), cancel() and failFromRowErrors() (16 cases). Workers load their stale object before signalling readiness. Tests observe their actual connection in `performance_schema.data_lock_waits`, commit the winning service call, and assert the returned status, entire stored winning row, journal count and error/warning counters remain intact. This includes cancellation winning against both new methods and cancellation losing against both new methods.

## Original file provenance

No workbook was generated or rewritten for these checks. The exact local files were copied byte for byte to the two historical test paths and mounted read-only into disposable PHP test containers.

| Historical input | Local original found | SHA256 |
|---|---|---|
| БАЗА АВТО исправлена(3).xlsx | `/home/sliplive1991/avtoporogi_new_shop/dvashop/storage/app/private/imports/БАЗА АВТО исправлена.xlsx` (also present in several stored uploads) | `454880aa496b4289318e43d386ff9d5792775784ccf80e334c11bdb015b228df` |
| БАЗА АВТО исправлена(4).xlsx | `/home/sliplive1991/avtoporogi_new_shop/base_auto.xlsx` (byte-identical copy also in the local Windows Downloads folder) | `42d5748dad528c4632ebbbc81befeeeb3cc3aa8ee053b8953a76b8742190e4fb` |

The second hash is independently recorded as `new_excel_sha256` alongside the first hash in the pre-existing original-workspace `docs/import/failed-images-2026-11-02/excel-comparison.json`. That historical evidence is preserved unchanged as [historical-image-comparison.json](historical-image-comparison.json). Identity is established by those historical hashes, rather than by the current on-disk names. The test now pins both SHA256 values. It checks every cell on every sheet after removing empty I:K from the old file, as well as header-based semantic equality. No historical fixture is replaced by the separate synthetic shift test.

## Final validation

Both complete targeted files, excluding the unrelated `full_load` group:

```sh
php vendor/bin/pest -c docs/import/full-start-2026-11-03/mysql.phpunit.xml tests/Feature/Import/ImportRunWriteAmplificationTest.php tests/Feature/Import/FailedImportImageRetryTest.php --exclude-group full_load --log-junit docs/import/binlog-2026-11-04/final-targeted-mysql.xml
php vendor/bin/pest tests/Feature/Import/ImportRunWriteAmplificationTest.php tests/Feature/Import/FailedImportImageRetryTest.php --exclude-group full_load --log-junit docs/import/binlog-2026-11-04/final-targeted-sqlite.xml
vendor/bin/pint --test app/Services/ImportStatusService.php tests/Feature/Import/ImportRunWriteAmplificationTest.php tests/Feature/Import/FailedImportImageRetryTest.php tests/Support/ImportRowCrashWorker.php
```

MySQL final status/payload/row/image-journal suite: **51 passed, zero skips, 406 assertions**, including all **16** two-connection terminal races (`final-writers-monotonic-mysql.xml`). MySQL `FailedImportImageRetryTest`: **37 passed, zero skips, 2429 assertions** (its suite in `final-targeted-mysql.xml`). SQLite has 37 additional assertions because its fixture setup checks the memory database per case.

Two preliminary MySQL runs stopped in the readiness barrier before the child marker, without reaching the lock-wait assertion for those cases. Diagnostics showed a still-started child and no exit code/output. The barrier now uses a monotonic `hrtime()` deadline, re-reads the readiness marker after polling, and includes process status/exit/output in failure diagnostics. The successful final rerun used:

```sh
php vendor/bin/pest -c docs/import/full-start-2026-11-03/mysql.phpunit.xml tests/Feature/Import/ImportRunWriteAmplificationTest.php --exclude-group full_load --log-junit docs/import/binlog-2026-11-04/final-writers-monotonic-mysql.xml
```

Preliminary raw artifacts are retained as `final-targeted-mysql.xml` (86 passed, 2 readiness failures; all 37 image tests passed) and `final-writers-mysql.xml` (49 passed, 2 readiness failures with process diagnostics). They are not represented as green whole-suite runs. The final status/payload suite passes all 51 cases; no application or image-fixture changes followed the successful full image run. Lock-wait, winner-row equality, status and counter assertions were not relaxed.

SQLite: **69 passed, 19 MySQL-only skips, 2747 assertions**. `FailedImportImageRetryTest`: **37 passed, zero skips, 2466 assertions**, including the actual historical pair. Pint: **4 files pass**. `git diff --check` passes.

Runs use separate disposable PHP containers, SQLite memory or owned random schemas on the dedicated `dvashop_strict_import_mysql_20261027` MySQL server, additive migrations, fake storage/network/queue as defined by the suites. The shared vendor mount is read-only; Pest emits a non-failing result-cache write notice after completion. Neither application code nor tests access production or import #10. No merge, deployment or importer architecture change was made. The other five historical real-source scenarios remain outside this verification and are listed in [REAL-FIXTURES.md](REAL-FIXTURES.md).
