#!/usr/bin/env python3
"""Copy existing suites for additive-only isolated SQLite regression verification."""
import pathlib
import sys

root = pathlib.Path(__file__).resolve().parents[3]
out = pathlib.Path(sys.argv[1]).resolve()
if out.exists():
    raise SystemExit("Choose a new temporary output directory; nothing will be overwritten")
out.mkdir(parents=True)
names = [
    "CatalogFullAssortmentTest", "CatalogImportConfirmationTest", "CatalogImportAsyncPreviewTest",
    "CatalogImportProductPlanTest", "CatalogImportVariantPlanTest", "CatalogSafePartialImportTest",
    "CatalogSafePartialIsolationTest", "CatalogImportControlTest", "CatalogImportLifecycleHardeningTest",
    "CatalogSourceRulesTest",
]
for name in names:
    source = next((root / "tests").rglob(name + ".php"))
    text = source.read_text()
    marker = "uses(RefreshDatabase::class);"
    if marker not in text:
        raise SystemExit(f"Unexpected database setup in {source}")
    text = text.replace(marker, r"""uses(\Tests\TestCase::class);
$_SERVER['TEST_TOKEN'] ??= 'start-regression-'.bin2hex(random_bytes(8));
beforeEach(function (): void {
    expect(app()->environment())->toBe('testing');
    expect(\Illuminate\Support\Facades\DB::getDriverName())->toBe('sqlite');
    expect(\Illuminate\Support\Facades\DB::connection()->getDatabaseName())->toBe(':memory:');
    $this->artisan('migrate', ['--force' => true]);
});""")
    text = text.replace("__DIR__", repr(str(source.parent)))
    (out / source.name).write_text(text)
print(out)
