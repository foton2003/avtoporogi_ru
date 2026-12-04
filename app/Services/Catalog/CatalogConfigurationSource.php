<?php

namespace App\Services\Catalog;

use App\Models\CatalogConfiguration;
use App\Models\PartType;
use App\Services\Import\CatalogImportTypeSchema;
use App\Support\CatalogText;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Structural aliases only. All configuration prices come from the supplied CSV. */
final class CatalogConfigurationSource
{
    public static function targetPaths(array $row): array
    {
        return $row['target_paths'] ?? [$row['type']];
    }

    public static function managedPaths(): array
    {
        return PartType::whereIn('id', CatalogConfiguration::select('part_type_id'))->pluck('full_slug')->all();
    }

    public const VALUES = [
        'profile' => ['Стандартный' => 'standard', 'Увеличенный' => 'increased'],
        'position' => ['Левый' => 'left', 'Правый' => 'right', 'Левый + Правый' => 'both'],
        'material' => ['ХКС' => 'cold_rolled', 'Оцинковка' => 'galvanized'],
        'thickness' => ['0,8 мм' => '0_8mm', '1 мм' => '1mm', '1,5 мм' => '1_5mm'],
    ];

    public static function signature(array $options): string
    {
        ksort($options);

        return hash('sha256', json_encode($options, JSON_THROW_ON_ERROR));
    }

    public function read(string $path): array
    {
        $result = $this->inspect($path);
        if ($result['errors'] !== []) {
            throw new RuntimeException($result['errors'][0]['message']);
        }

        return $result['rows'];
    }

    /** Parse each physical row; one bad type never borrows a price or configuration. */
    public function inspect(string $path): array
    {
        $file = fopen($path, 'rb');
        if ($file === false) {
            throw new RuntimeException('Не найден CSV конфигураций.');
        }
        $rows = [];
        $errors = [];
        $blocked = [];
        $global = false;
        $seen = [];
        $lineNumber = 1;
        try {
            if (fread($file, 3) !== "\xEF\xBB\xBF") {
                rewind($file);
            }
            $header = array_map(fn ($v) => CatalogText::plain(ltrim((string) $v, "\xEF\xBB\xBF")), fgetcsv($file, escape: '') ?: []);
            $required = ['Название', 'Профиль', 'Положение', 'Материал', 'Толщина металла', 'Цена'];
            $sourceHeaders = in_array('Профиль', $header, true) ? $required : array_values(array_diff($required, ['Профиль']));
            if (count($header) !== count($sourceHeaders) || count(array_unique($header)) !== count($sourceHeaders) || array_diff($sourceHeaders, $header) !== []) {
                throw new RuntimeException('Неожиданная структура CSV конфигураций.');
            }
            $historical = [];
            if (! in_array('Профиль', $header, true)) {
                foreach (CatalogConfiguration::query()->join('part_types', 'part_types.id', '=', 'catalog_configurations.part_type_id')
                    ->get(['catalog_configurations.options', 'part_types.full_slug']) as $configuration) {
                    $options = $configuration->options;
                    $profile = $options['profile'] ?? '-';
                    unset($options['profile']);
                    $historical[$configuration->full_slug][self::signature($options)][$profile] = true;
                }
            }
            while (($line = fgetcsv($file, escape: '')) !== false) {
                $lineNumber++;
                if ($line === [null]) {
                    continue;
                }
                $line = array_map(fn ($v) => CatalogText::plain((string) $v), $line);
                if (count($line) === count($sourceHeaders)) {
                    $byHeader = array_combine($header, $line);
                    $line = array_map(fn ($name) => $byHeader[$name] ?? '-', $required);
                    if (! in_array('Профиль', $header, true)) {
                        $profiles = [];
                        foreach (self::VALUES['profile'] as $label => $code) {
                            if (preg_match('/(?<![\pL\pN])'.preg_quote($label, '/').'(?![\pL\pN])/iu', $line[0])) {
                                $profiles[] = $label;
                            }
                        }
                        $line[1] = count($profiles) === 1 ? $profiles[0] : '-';
                        if (count($profiles) > 1) {
                            $line[1] = 'Неоднозначный профиль в названии';
                        }
                    }
                }
                $type = null;
                $field = 'Название';
                try {
                    if (count($line) !== 6 || $line[0] === '') {
                        throw new RuntimeException('Пустой тип детали или неверное количество колонок.');
                    }
                    $type = app(CatalogImportTypeSchema::class)->resolve($line[0]);
                    $options = [];
                    foreach (array_keys(self::VALUES) as $i => $group) {
                        $field = $required[$i + 1];
                        $value = $line[$i + 1];
                        if ($value === '-') {
                            continue;
                        }
                        $options[$group] = self::VALUES[$group][$value] ?? throw new RuntimeException('Неизвестная характеристика: '.$value);
                    }
                    if (! in_array('Профиль', $header, true)) {
                        $withoutProfile = $options;
                        unset($withoutProfile['profile']);
                        $profiles = array_keys($historical[$type][self::signature($withoutProfile)] ?? []);
                        $namedProfile = $options['profile'] ?? null;
                        if (count($profiles) === 1 && ($profiles[0] === '-' || $namedProfile === null || $profiles[0] === $namedProfile)) {
                            unset($options['profile']);
                            if ($profiles[0] !== '-') {
                                $options['profile'] = $profiles[0];
                            }
                        } elseif ($profiles !== [] && ($namedProfile === null || ! in_array($namedProfile, $profiles, true) || in_array('-', $profiles, true))) {
                            $field = 'Профиль';
                            throw new RuntimeException('Название не определяет единственный исторический профиль конфигурации.');
                        }
                    }
                    if ($options === []) {
                        throw new RuntimeException('Отсутствуют обязательные характеристики конфигурации.');
                    }
                    $options = array_filter(array_replace(array_fill_keys(array_keys(self::VALUES), null), $options), fn ($value) => $value !== null);
                    $field = 'Цена';
                    $signature = self::signature($options);
                    if (isset($seen[$type.':'.$signature])) {
                        throw new RuntimeException('Повторная комбинация для «'.$line[0].'».');
                    }
                    $seen[$type.':'.$signature] = true;
                    $rows[] = ['row' => $lineNumber, 'group' => $line[0], 'type' => $type, 'signature' => $signature, 'options' => $options,
                        'price' => app(CatalogBulkPrices::class)->price(str_replace(',', '.', $line[5]))];
                } catch (RuntimeException|\InvalidArgumentException|ValidationException $e) {
                    $global = $global || count($line) !== 6 || ($line[0] ?? '') === '';
                    $affected = [];
                    $schema = app(CatalogImportTypeSchema::class);
                    if ($type === null && ($line[0] ?? '') !== '') {
                        $affected = $schema->candidates($line[0]);
                        $collision = implode('/', array_map(CatalogText::normKey(...), explode('/', $line[0])));
                        if ($affected === [] && isset($schema->types()[$collision])) {
                            $affected[] = $collision; // Diagnostic hold only; never adopts the colliding type.
                        }
                    }
                    if ($type !== null) {
                        $affected = [$type, ...($schema->configurationTargets($line[0]) ?? [])];
                        $parentPath = $type;
                        while (str_contains($parentPath, '/')) {
                            $parentPath = substr($parentPath, 0, strrpos($parentPath, '/'));
                            $affected[] = $parentPath;
                        }
                    }
                    foreach ($affected as $target) {
                        $blocked[$target] = true;
                    }
                    $errors[] = ['code' => 'invalid_csv_row', 'row' => $lineNumber, 'field' => $field,
                        'part_type_full_slug' => $type, 'affected_types' => $affected, 'source_value' => $line[0] ?? null, 'message' => 'CSV, строка '.$lineNumber.': '.$e->getMessage(),
                        'action' => 'Сохранить все товары и конфигурации затронутого типа.'];
                }
            }
        } finally {
            fclose($file);
        }
        if ($rows === [] && $errors === []) {
            throw new RuntimeException('Пустой CSV конфигураций.');
        }

        // Ancestor projection requires an exact option value matching the child segment.
        $schema = app(CatalogImportTypeSchema::class);
        $types = $schema->types();
        foreach ($rows as &$row) {
            $approvedTargets = $schema->configurationTargets($row['group']);
            $row['target_paths'] = $approvedTargets ?? [$row['type']];
            if ($approvedTargets !== null) {
                $row['target_evidence'] = 'approved_configuration_targets';

                continue;
            }
            $base = $types[$row['type']] ?? null;
            if ($base === null) {
                continue;
            }
            foreach ($types as $key => $type) {
                if ($key === $row['type']) {
                    continue;
                }
                // A profile-specific child may also serve an existing generic parent.
                if (str_starts_with($row['type'], $key.'/')) {
                    foreach ($row['options'] as $group => $code) {
                        $label = array_search($code, self::VALUES[$group] ?? [], true);
                        if ($label && $schema::label($label) === $schema::label($base['title'])) {
                            $row['target_paths'][] = $key;
                        }
                    }
                }
            }
            $row['target_paths'] = array_values(array_unique($row['target_paths']));
        }
        unset($row);

        $expanded = [];
        foreach ($rows as $row) {
            foreach ($row['target_paths'] as $type) {
                $key = $type.':'.$row['signature'];
                if (isset($expanded[$key])) {
                    $blocked[$type] = true;
                    $errors[] = ['code' => 'conflicting_configuration', 'row' => $row['row'], 'field' => 'Название',
                        'part_type_full_slug' => $type, 'source_value' => $row['group'],
                        'message' => 'Две исходные строки задают одну конфигурацию типа '.$type.'.',
                        'related_row' => $expanded[$key], 'action' => 'Сохранить все конфигурации и товары этого типа.'];
                }
                $expanded[$key] = $row['row'];
            }
        }
        foreach ($rows as &$row) {
            if (isset($blocked[$row['type']])) {
                foreach ($row['target_paths'] as $target) {
                    $blocked[$target] = true;
                }
            }
            $row['target_paths'] = array_values(array_diff($row['target_paths'], array_keys($blocked)));
        }
        unset($row);

        return ['rows' => array_values(array_filter($rows, fn ($r) => $r['target_paths'] !== [])),
            'errors' => $errors, 'blocked_types' => array_keys($blocked), 'global_error' => $global];
    }
}
