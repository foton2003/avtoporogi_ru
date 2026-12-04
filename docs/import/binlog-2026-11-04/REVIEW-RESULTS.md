# PR #12 — review corrections to a7f6753

The approved architecture is retained. Additional code changes address only the reviewed rollback, journal visibility, terminal transitions and redundant image-reservation JSON writes. No production operations, production worker startup, import #10 action, merge, deployment or binlog cleanup were performed.

Final closure of the two remaining requested items: [FINAL-CHECKS.md](FINAL-CHECKS.md), including historical file provenance and final targeted test artifacts.

## Reproduction and correction

- Eight baseline regressions failed before the fix (`review-reproduced.xml`): duplicate product registration, buffered vehicle journals, and six stale-object terminal transitions.
- Protocol image tasks now insert synchronously in the row transaction; ordinary problem logs remain bounded batches. One image key has one journal/count, transaction rollback removes its outbox too, and row retry does not duplicate the database queue job.
- `cancel()` / `fail()` lock and read the current row before transition checks. Six two-connection MySQL tests observe a real row-lock wait and preserve the winning terminal status and its single journal/counter.
- Migration down restores verified legacy payloads, creates the corrected v3-named guard, then removes v4. A failed restore leaves v4 active; up reinstalls v4 before removing v3. The actual b921ed88003c75bfbb16a03992c804e0f6635b19 checkout boots separately and successfully starts/finishes FULL with one protected explicit-absence archive; unauthorized edits remain blocked. `previous-release-result.json` records the old source hash and result.
- Current vehicle registration uses the existing durable image_task reservation. Historical queued_vehicle_image_keys and the legacy reservation API remain supported, without appending new keys in current producers.

## Measured MySQL 8.4 ROW/FULL image registrations

Local MySQL 8.4.10, ROW/FULL, compression OFF; production was reported as 8.4.11. Unique synthetic vehicle IDs/URLs, actual enqueue/journal/counter/payload SQL, Queue::fake(), no downloads. Each interval is sequential on the dedicated binlog server; setup/migrations are excluded. Functional tests use another server. Wall times are single local samples with shared host IO, not production promises. SQL count includes the final SHOW BINARY LOGS read.

| Registrations | Before binlog bytes | After binlog bytes | Reduction | SQL before / after | Seconds before / after | PHP peak bytes before / after |
|---:|---:|---:|---:|---:|---:|---:|
| 2000 | 289,360,814 | 3,724,676 | 77.69× | 18,001 / 12,001 | 86.528 / 43.101 | 61,341,696 / 59,244,544 |
| 10000 | 7,202,805,623 | 18,636,678 | 386.49× | 90,001 / 60,001 | 988.988 / 256.721 | 73,924,608 / 67,633,152 |

All intervals retain exactly N task logs and queued_images=N. The baseline reservation payload ends at 142,894 / 718,895 bytes for 2000 / 10000 keys (`images-legacy-payload-bytes.tsv`); rewriting it at each registration produces quadratic row-image logging. Current producers create no new legacy-key payload and generate linear binlog. Raw JSON reports and the benchmark script are alongside this report.

## Verification

| Report | Passed | Skipped | Assertions |
|---|---:|---:|---:|
| `review-regressions-final.xml` | 763 | 30 | 9851 |
| `review-sqlite-final.xml` | 27 | 9 | 242 |
| `review-mysql-checked.xml` | 35 | 0 | 266 |
| `review-image-lifecycle.xml` | 3 | 0 | 29 |
| `previous-release-verified.xml` | 1 | 0 | 17 |

Pint --test: all 11 changed PHP files pass. git diff --check passes. The SQLite safety suite includes the fresh 2119-row FULL fault-injection scenario (839 row errors, 1688 injected warnings, detailed export, zero archival). MySQL safety includes a real SIGKILL before/after row commit with a database queue job and concurrent image counter changes. The previous-release test checks CREATE v3 precedes DROP v4 and uses the old application classes, not a new-code emulation.

**The complete real-source regression set remains incomplete.** Five historical real-file scenarios still lack verified input fixtures; the historical image pair is now verified (see [final checks](FINAL-CHECKS.md)); their exact test names, env variables, filenames and known SHA256 are in [REAL-FIXTURES.md](REAL-FIXTURES.md). Other SQLite skips require dedicated MySQL / previous-release setup and are not additional missing source files.

## Files and operational limits

Full follow-up inventory: [REVIEW-CHANGED-FILES.txt](REVIEW-CHANGED-FILES.txt). Application changes: CatalogImportDatabaseGuards, ImportImageTasks, ImportLogger, ImportStatusService and the payload migration down(). Tests/support and README/rollback/fixture/measurement reports are included. No new schema objects were added in this follow-up.

Use the updated [rollout/rollback and #10 proposal](ROLLOUT-AND-RUN-10.md). Per-run --restore alone does not restore old fullArchiveReady(): the v3 guard must be restored before switching code. Keep all import metadata writers stopped during rollback; never remove v4 first. Rolling back application code restores the original amplification risk. Legacy reserve() can still grow historical JSON if an external old producer invokes it; current repository producers exclusively use queue()/enqueue(). JSON task lookups and per-task hot counter writes remain; this is a binlog fix, not a new task-index subsystem. All local measured schemas/binlogs and earlier untracked reports are retained.
