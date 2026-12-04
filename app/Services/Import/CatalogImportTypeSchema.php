<?php

namespace App\Services\Import;

use App\Models\ImportRun;
use App\Models\PartType;
use App\Support\CatalogText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/** Read-only type identities from the current tree and verified, recorded source bindings. */
final class CatalogImportTypeSchema
{
    private ?array $types = null;

    private array $aliases = [];

    private array $declared = [];

    private ?array $configurationTargets = null;

    public function withCsv(string $path, callable $callback): mixed
    {
        $before = $this->declared;
        $sha256 = is_file($path) ? hash_file('sha256', $path) : false;
        $file = fopen($path, 'rb');
        if ($file === false) {
            throw new InvalidArgumentException('CSV недоступен.');
        }
        try {
            if (fread($file, 3) !== "\xEF\xBB\xBF") {
                rewind($file);
            }
            $headers = array_map(fn ($v) => CatalogText::plain(ltrim((string) $v, "\xEF\xBB\xBF")), fgetcsv($file, escape: '') ?: []);
            $nameColumn = array_search('Название', $headers, true);
            while (($row = fgetcsv($file, escape: '')) !== false) {
                $title = CatalogText::plain($row[$nameColumn === false ? 0 : $nameColumn] ?? '');
                if ($title !== '' && str_contains($title, '/') && $this->candidates($title) === []) {
                    $parts = array_map(CatalogText::plain(...), explode('/', $title));
                    $key = implode('/', array_map(CatalogText::normKey(...), $parts));
                    $this->declared[$key] = ['title' => end($parts), 'full_title' => implode(' / ', $parts), 'full_slug' => $key];
                }
            }

            $result = $callback();
            if (! is_string($sha256) || ! hash_equals($sha256, (string) hash_file('sha256', $path))) {
                throw new InvalidArgumentException('CSV изменился во время проверки источников.');
            }

            return $result;
        } finally {
            fclose($file);
            $this->declared = $before;
        }
    }

    public function refresh(): void
    {
        $this->types = null;
        $this->aliases = [];
        $this->configurationTargets = null;
    }

    public function types(): array
    {
        if ($this->types === null) {
            $this->types = [];
            if (Schema::hasTable('part_types')) {
                foreach (PartType::withTrashed()->get() as $type) {
                    $this->types[$type->full_slug] = $type->only(['id', 'title', 'full_title', 'full_slug']);
                    foreach ([$type->full_title, $type->full_slug] as $label) {
                        $this->aliases[self::lookupKey($label)][$type->full_slug] = true;
                    }
                }
            }
            if (Schema::hasTable('catalog_import_type_bindings')) {
                foreach (DB::table('catalog_import_type_bindings')->where('source', 'catalog')->orderBy('id')->get() as $binding) {
                    $type = collect($this->types)->firstWhere('id', (int) $binding->part_type_id);
                    if ($type && $binding->approved_by && $binding->approved_at
                        && hash_equals($binding->label_key, self::bindingKey($binding->label))) {
                        $this->aliases[self::lookupKey($binding->label)][$type['full_slug']] = true;
                    }
                }
            }
            if (Schema::hasTable('import_runs')) {
                foreach (ImportRun::whereNotNull('initialized_at')->where('type', 'catalog')->get(['detail_columns']) as $run) {
                    foreach ($run->detail_columns ?? [] as $header) {
                        $key = $header['part_type_full_slug'] ?? null;
                        $type = $this->types[$key] ?? collect($this->types)->firstWhere('id', (int) ($header['part_type_id'] ?? 0));
                        // A recorded ID is only a live foreign key, never a historical numeric allowlist.
                        if (! $type || (int) ($header['part_type_id'] ?? 0) !== $type['id']) {
                            continue;
                        }
                        if (filled($header['parent_title'] ?? null) && filled($header['detail_title'] ?? null)) {
                            $this->aliases[self::lookupKey($header['parent_title'].' / '.$header['detail_title'])][$type['full_slug']] = true;
                        }
                        foreach (['full_detail_title', 'detail_title'] as $field) {
                            if (filled($header[$field] ?? null)) {
                                $this->aliases[self::lookupKey($header[$field])][$type['full_slug']] = true;
                            }
                        }
                    }
                }
            }
        }

        return $this->types + $this->declared;
    }

    public function candidates(string $label, ?string $parent = null): array
    {
        $types = $this->types();
        $keys = array_keys($this->aliases[self::lookupKey($label)] ?? []);
        foreach ($types as $key => $type) {
            if ((! str_contains($label, '/') && self::label($type['full_title']) === self::label($label))
                || self::lookupKey($type['full_title']) === self::lookupKey($label)) {
                $keys[] = $key;
            }
            // Two exact serializations of an existing path: ancestor + leaf or leaf + ancestor.
            // Word order *inside* each segment and grammatical endings are never changed.
            $segments = explode(' / ', $type['full_title']);
            if (! str_contains($label, '/') && count($segments) > 1) {
                $leaf = array_pop($segments);
                foreach ([implode(' ', [...$segments, $leaf]), implode(' ', [$leaf, ...$segments])] as $serialization) {
                    if (self::label($serialization) === self::label($label)) {
                        $keys[] = $key;
                    }
                }
            }
            if ($parent !== null && self::label($type['title']) === self::label($label)
                && self::label(implode(' / ', array_slice(explode(' / ', $type['full_title']), 0, -1))) === self::label($parent)) {
                $keys[] = $key;
            }
        }
        $keys = array_values(array_unique($keys));
        if ($parent !== null) {
            $prefix = CatalogText::normKey($parent).'/';
            $keys = array_values(array_filter($keys, fn ($key) => str_starts_with($key, $prefix)
                || self::label($types[$key]['full_title']) === self::label($parent.' '.$label)));
        }

        return $keys;
    }

    public function resolve(string $label, bool $allowNew = true): string
    {
        $keys = $this->candidates($label);
        if (count($keys) > 1) {
            throw new InvalidArgumentException('Неоднозначный тип «'.$label.'»: '.implode(', ', $keys));
        }

        if ($keys !== []) {
            return $keys[0];
        }
        $proposed = implode('/', array_map(CatalogText::normKey(...), explode('/', $label)));
        if (isset($this->types()[$proposed])) {
            throw new InvalidArgumentException('Технический ключ совпал, но соответствие написания типа не подтверждено: «'.$label.'».');
        }

        return $allowNew ? $proposed : throw new InvalidArgumentException('Неизвестный тип «'.$label.'». Укажите полный путь.');
    }

    public static function bindingKey(string $label): string
    {
        return hash('sha256', self::lookupKey($label));
    }

    public function bindingsFingerprint(): string
    {
        $bindings = Schema::hasTable('catalog_import_type_bindings')
            ? DB::table('catalog_import_type_bindings')->where('source', 'catalog')->orderBy('id')->get()->all() : [];

        $targets = Schema::hasTable('catalog_import_configuration_targets')
            ? DB::table('catalog_import_configuration_targets')->where('source', 'catalog')->orderBy('id')->get()->all() : [];

        return hash('sha256', json_encode([$bindings, $targets], JSON_THROW_ON_ERROR));
    }

    /** Explicit configuration applicability is distinct from type identity. */
    public function configurationTargets(string $label): ?array
    {
        if ($this->configurationTargets === null) {
            $this->configurationTargets = [];
            if (Schema::hasTable('catalog_import_configuration_targets')) {
                $types = collect($this->types())->keyBy('id');
                foreach (DB::table('catalog_import_configuration_targets')->where('source', 'catalog')->orderBy('id')->get() as $binding) {
                    if ($binding->approved_by && $binding->approved_at && $binding->label_key === self::bindingKey($binding->label)) {
                        $this->configurationTargets[$binding->label_key][] = $types->get($binding->part_type_id)['full_slug']
                            ?? throw new InvalidArgumentException('Подтверждённый тип конфигурации больше не существует: '.$binding->label);
                    }
                }
            }
        }

        return $this->configurationTargets[self::bindingKey($label)] ?? null;
    }

    private static function lookupKey(string $label): string
    {
        return str_contains($label, '/')
            ? 'path:'.implode('/', array_map(self::label(...), explode('/', $label)))
            : 'label:'.self::label($label);
    }

    /** Technical normalization only: preserve word order and grammatical form. */
    public static function label(string $value): string
    {
        return mb_strtolower(preg_replace('/\\s+/u', ' ', trim(CatalogText::plain($value, 1000))));
    }
}
