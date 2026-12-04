#!/usr/bin/env python3
"""Copies only: additive migrate on SQLite memory, retains original fixture paths."""
import pathlib
import sys

root = pathlib.Path(__file__).resolve().parents[3]
out = pathlib.Path(sys.argv[1]).resolve()
runtime_root = pathlib.Path(sys.argv[2]) if len(sys.argv) > 2 else root
mode = sys.argv[3] if len(sys.argv) > 3 else 'sqlite'
if mode not in ['sqlite', 'mysql', 'mysql-guards']:
    raise SystemExit('Expected sqlite, mysql or mysql-guards')
if out.exists():
    raise SystemExit('Choose a new output directory; existing files are preserved')
out.mkdir(parents=True)
sources = list((root / 'tests/Feature/Import').glob('*Test.php'))
sources += [root / 'tests/Feature/Filament/CatalogImportAuthorizationTest.php',
            root / 'tests/Unit/CatalogImportCellTest.php', root / 'tests/Unit/CatalogImportPriceResolverTest.php']
for source in sorted(sources):
    mysql_names = ['CatalogImportPreviewQueueMySqlTest.php', 'CatalogProtectedInventoryMySqlTest.php', 'CatalogSafePartialMySqlLockTest.php', 'ImportImageLifecycleMySqlTest.php']
    if mode == 'mysql' and source.name not in mysql_names:
        continue
    if mode == 'mysql-guards' and source.name != 'CatalogFullAssortmentTest.php':
        continue
    if source.name == 'ImportRunWriteAmplificationTest.php':
        continue
    text = source.read_text()
    text = text.replace('uses(RefreshDatabase::class);', '').replace('uses(TestCase::class, RefreshDatabase::class);', '')
    text = text.replace("'migrate:fresh'", "'migrate'")
    text = text.replace('__DIR__', repr(str(runtime_root / source.parent.relative_to(root))))
    setup = r"""
uses(\Tests\TestCase::class);
beforeEach(function (): void {
    expect(app()->environment())->toBe('testing');
    expect(\Illuminate\Support\Facades\DB::getDriverName())->toBe('sqlite');
    expect(\Illuminate\Support\Facades\DB::connection()->getDatabaseName())->toBe(':memory:');
    $_SERVER['TEST_TOKEN'] ??= 'binlog-regression-'.bin2hex(random_bytes(8));
    $this->artisan('migrate', ['--force' => true]);
});
"""
    if mode != 'sqlite':
        setup = r"""
uses(\Tests\TestCase::class);
beforeEach(function (): void { \Tests\Support\FullStartDatabase::prepare(); });
"""
    if mode == 'mysql-guards':
        setup += r"""
beforeEach(function (): void { \Illuminate\Support\Facades\DB::beginTransaction(); });
afterEach(function (): void {
    while (\Illuminate\Support\Facades\DB::transactionLevel() > 0) {
        \Illuminate\Support\Facades\DB::rollBack();
    }
});
"""
    text = text.replace('<?php', '<?php\n' + setup, 1)
    (out / source.name).write_text(text)
print(out)
