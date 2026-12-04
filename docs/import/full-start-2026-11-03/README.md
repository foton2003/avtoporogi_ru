# FULL import startup fix — local verification, 2026-11-03

## Finding and execution path

Baseline: production release `4727b57cb6fbd89ab1386bfcaa98014a48a68ad8`. Backend files under investigation matched that release in the existing working branch. Work is isolated in `fix/full-import-start` based on `origin/main`; existing uncommitted assets and older reports were preserved.

The confirmation path is `CatalogImportPreviewService::work` → `CatalogConfigurationInstallation::confirmImport` → queue `CatalogImportStartJob`. Start previously held the catalogue/run transaction through `prepareRows`, `CatalogSourceContract::validate`, configuration installation and `CatalogImportSnapshot::prepare`, then queued the first chunk. Within one start the authoritative FULL plan was computed **three times**: source-contract validation, installation preview and installation assertion. Review binding also calculated the distinct variant report. Repeated plans reread XLSX and rehydrated products/variants/fitments/images. A raw 100,000-row header scan was performed by assortment policy even with no skipped rows. FULL variant outcomes redundantly calculated fingerprints already obtained by assortment planning.

These costs are demonstrated locally, not inferred solely from the 600-second production timeout. There are no historical production phase traces, so the exact phase that killed #9 cannot be proved retrospectively. Preview cost and swap pressure remain relevant; FULL planning is not the only measured stage.

## Changes and safety boundaries

* Aggregate phase start/end logs record run ID, wall seconds, allocated/peak PHP memory and deltas. No per-product SQL/payload logging. Phases cover baseline, rows, identity, assortment, variants, confirmation, freshness, installation, snapshot and atomic application.
* Prepare XLSX rows once per start; replay the newly verified JSONL and scoped headers in subsequent planners. Source SHA256 is checked before/after preparation and replay; prepared JSONL SHA256 is retained from creation and checked again before application. **Persisted preview artifacts are never trusted/reused.**
* Ephemeral plan memoization exists only inside one start attempt, keyed by exact source paths/hashes, source mode, vehicle decisions and output flags. It is cleared in `finally`. FULL validation still executes; installation and assertion reuse its exact result only after final freshness checks. The separate variant review remains separately calculated when its output mode differs.
* Avoid raw header scan unless skipped rows actually exist. Avoid loading fitments/images and computing duplicate per-product fingerprints in FULL variant outcomes where those fingerprints are unused. Existing assortment protection fingerprints and safe_partial defaults remain intact.
* Heavy confirmation/start preparation runs outside write transactions. Before computation and at final publication take a raw catalogue SHA256 under the existing `CatalogPriceGuard`. Fingerprint reads use batches of 500, including products, variants/options, fitments, images, characteristics, vehicle hierarchy, types, configurations, templates, protections, bindings, targets and matrix sources. Only variant stock quantity and its update timestamp are excluded, consistently with existing preservation rules; stock/ordering changes are preserved rather than overwritten.
* Final guarded transaction validates catalogue fingerprint, consent/run binding, ownership and lease, source SHA256, JSONL SHA256 and original review consent; then installs matrix, seals scope, creates snapshot, initializes counters and inserts exactly one first chunk. With the production database queue on the same DB, queue insertion commits/rolls back with initialization. Other adapters use after-commit dispatch (cross-system atomicity is not claimed).
* Confirmation publication similarly commits consent, run status, database queue insertion and preview state together. Existing specialized safe_partial reservation flow is retained.
* Serialized ownership token + attempt number + 630-second lease fence late/duplicate workers; both queue overlap locks expire. Timeout stays **600 seconds**, retry_after is not changed. `failOnTimeout` and fresh-instance Laravel `failed()` callback terminate only owned/uninitialized FULL/excel starts; initialized, paused and foreign-owned runs are protected. Pause releases only the owner's startup lease.
* Read-only progress label and `catalog-import:recover-starts` inspection identify proven abandoned starts. Explicit `--apply` requires a concrete run ID and only records failure/logs. Database queue absence is checked including reserved/delayed jobs; unknown payloads/drivers block recovery. Live leases/recent activity, paused, initialized or processed runs are never recovered. No automatic recovery schedule, retry or resume was added.

No migrations, schema changes, new dependencies, production actions or timeout increases. Existing FULL limits, vehicle decisions/Make→Model→Generation checks, manual protections, reviewed configuration/types, archive guards and atomic assortment publication remain enforced.

## Measurements

PHP 8.4 local Docker image `dvashop-php:local`, SQLite `:memory:`, synthetic fixtures with eight variants per product; normal catalogue migrations/seeders, fake storage and fake chunk dispatch. The measured interval is **start-job handle only**, after fixture creation, preview and confirmation. No image downloads, chunk processing or full catalogue publication are included.

| Dataset | Implementation | Start wall time | SQL events | PHP peak allocated |
|---|---|---:|---:|---:|
| 1,000 vehicles / 1,000 products / 8,000 variants | release baseline + phase instrumentation | 18.944 s | 944 | 125 MiB |
| identical | fix | 7.147 s | 558 | 117 MiB |
| 2,119 vehicles × 9 part types / 19,071 products / 152,568 variants | fix only | 126.673 s | 6,262 | 483.004 MiB |

Same-size single-run comparison: 62.3% less wall time, 40.9% fewer SQL events. This is not a statistical benchmark or a production SLA. Dense container was capped at 3 GiB RAM/no swap; observed container RSS was approximately 600 MiB. PHP allocator peaks include warmed fixture allocations; they are not isolated plan-retained memory. Dense entire test took 407.704 seconds including fixture, preview and confirmation; **that is not startup duration**. Dense baseline was not run, and production files/hardware were not benchmarked.

| Start phase | Baseline 1k | Fixed 1k | Fixed dense |
|---|---:|---:|---:|
| Prepare rows | 0.191 s | 0.183 s | 0.687 s |
| Source preflight | 5.265 s | 4.133 s | 73.045 s |
| Separate current review/consent | inside installation | 2.603 s | 49.974 s |
| Installation | 13.360 s | 0.017 s | 0.125 s |
| Final application transaction | almost entire start | 0.116 s | 1.867 s |

`before.json`, `after.json`, `dense-after.json` and matching JUnit XML are raw measurements. Their legacy query `ms` fields are **not valid aggregate DB timings** (Laravel pretend/simulated queries can emit invalid/negative values); only event counts are used. The committed benchmark now records counts only and asserts a batch-scaled query ceiling, detecting per-product/variant query regressions without a flaky wall-time threshold.

## Test evidence

* `sqlite-final.xml`: 205 passed, 1 existing real-upload fixture test skipped because its external XLSX/CSV files are absent in the isolated worktree; 2,150 assertions. This combines 173 existing regression tests and the then-current 32 startup safety cases.
* `sqlite-safety.xml`: final expanded startup suite, **35 passed / 288 assertions**, no errors/failures/skips. Covers first FULL with installed matrix, duplicate delivery, live/expired/foreign owners, actual Laravel database-job timeout failure and Worker attempt exhaustion, failed delivery before claim, pause, concurrent imports, file/catalogue/consent/JSONL tampering, transaction rollback and database first-chunk insertion. Compares unchanged products, variants, fitments, manual images, orders/items; concurrent stock changes are preserved.
* `mysql-safety.xml`: 32 safety cases / 233 assertions on dedicated MySQL 8.4, plus `mysql-heartbeat.xml`: 2 null/old-heartbeat cases / 16 assertions. `mysql-failed-delivery.xml` verifies the final pre-claim failure case on MySQL separately.
* `sqlite-reproduction.xml`: 25 existing FULL assortment cases / 218 assertions passed using the committed regression-copy script.
* `sqlite-query-budget.xml`: same 1,000-product benchmark with the final batch-scaled query assertion. Raw benchmark reports each also passed queue/initialization assertions.
* Existing regression suites cover assortment archival, safe_partial isolation, configuration consent, asynchronous preview, product and variant plans, source rules, lifecycle and control. Source tests were copied to temporary files with only `RefreshDatabase` replaced by testing/in-memory assertions + additive `migrate` to avoid `migrate:fresh`; `__DIR__` references were pinned to originals. Source tests were not modified. See `prepare-regressions.py` to reproduce this isolation.
* Laravel Pint on all 17 changed PHP files and `git diff --check` passed.

All tests use SQLite in-memory or newly generated `dvashop_full_start_test_*` schemas on the dedicated local test host. The MySQL helper rejects non-test environment/host/schema, creates its own unique schema and resets only owned fixture rows. No working catalogue DB was reset. Test schemas/reports were retained locally.

## Reproduction

From project root with installed dependencies and PHP 8.4:

```sh
php vendor/bin/pest tests/Feature/Import/CatalogImportStartSafetyTest.php
START_BENCH_PRODUCTS=1000 START_BENCH_OUTPUT=/tmp/full-start.json php vendor/bin/pest tests/Feature/Import/CatalogImportStartPerformanceTest.php
START_BENCH_PRODUCTS=2119 START_BENCH_PARTS=9 START_BENCH_OUTPUT=/tmp/full-start-dense.json php vendor/bin/pest tests/Feature/Import/CatalogImportStartPerformanceTest.php
python3 docs/import/full-start-2026-11-03/prepare-regressions.py /tmp/full-start-regression
php vendor/bin/pest /tmp/full-start-regression
```

Use the committed test-only `mysql.phpunit.xml` only on the dedicated local MySQL container/network identified there; it deliberately cannot target production. No real .env credentials are required. The local verification image mounted this worktree plus existing vendor and public/build assets; no build/dependency regeneration was needed.

## Remaining limits

Production swap/IO, real workbook complexity and concurrent catalogue edits may change duration. Dense fixture does not represent a huge image gallery or every real-data anomaly. Raw fingerprint batches bound DB hydration, but planning still allocates existing per-batch structures. Final fingerprints add bounded work and deliberately reject unrelated relevant catalogue edits, requiring a fresh preview. New phase logs will show the actual production stage after an approved release.

A hard-killed worker cannot execute `failed()`: stale status is surfaced read-only and requires the explicitly approved per-run recovery action. Recovery refuses unknown queue drivers/payloads rather than guessing. A genuinely running job that exceeds the fixed lease cannot publish; the 600-second worker timeout remains the operating bound. Existing direct SQL writers outside the application catalogue guard are not made serializable by this fix.

See [RECOVERY-9.md](RECOVERY-9.md) for the approval-gated production plan. No recovery commands have been run against production.

## Changed runtime and test files

Runtime:

- `app/Jobs/CatalogImportStartJob.php`
- `app/Providers/AppServiceProvider.php`
- `app/Console/Commands/RecoverCatalogImportStarts.php`
- `app/Services/Catalog/CatalogConfigurationInstallation.php`
- `app/Services/Import/CatalogImportAssortmentPolicy.php`
- `app/Services/Import/CatalogImportPreviewService.php`
- `app/Services/Import/CatalogImportProductPlan.php`
- `app/Services/Import/CatalogImportVariantPlan.php`
- `app/Services/Import/CatalogImportStartPreparation.php`
- `app/Services/Import/CatalogImportStartState.php`
- `app/Services/Import/CatalogImportTiming.php`
- `app/Services/Import/ImportProgressService.php`
- `app/Services/SpreadsheetReader.php`

Tests: `tests/Feature/Import/CatalogImportStartSafetyTest.php`, `CatalogImportStartPerformanceTest.php`, `tests/Support/FullStartDatabase.php`, `FullStartFixture.php`. Documentation, isolated MySQL PHPUnit config, reproduction script and measured/JUnit reports are in this directory. No unrelated frontend assets are included.
