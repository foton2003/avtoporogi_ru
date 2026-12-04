<?php

namespace App\Services\Import;

use App\Support\CatalogText;

final class CatalogImportCell
{
    /** One/true or an entirely valid HTTP(S) URL list means one present detail. No network access. */
    public static function parse(mixed $value): ?array
    {
        if ($value === true) {
            $value = 'true';
        }
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }
        $normalized = mb_strtolower(CatalogText::plain($value, 1000));

        if ($normalized === 'true' || preg_match('/^1(?:\.0+)?$/D', $normalized) === 1) {
            return ['image_url' => null, 'price' => null, 'is_standard' => true];
        }
        // Do not flatten line breaks, truncate signed URLs, or split commas inside a URL.
        $parts = preg_split('~(?:\r\n|\r|\n)+|[\h]+(?=[a-z][a-z0-9+.-]*://)|,(?=\s*(?:[a-z][a-z0-9+.-]*://|\s))\s*~iu', preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', (string) $value));
        if ($parts === false) {
            return null;
        }
        $urls = [];
        foreach ($parts as $part) {
            $url = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $part) ?? trim($part);
            if ($url === '' || mb_strlen($url) > 2048 || str_contains($url, chr(92)) || preg_match('/[\x00-\x20\x7f]/', $url)
                || filter_var($url, FILTER_VALIDATE_URL) === false
                || ! in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
                || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null) {
                return null;
            }
            $urls[$url] = $url;
        }
        $limit = app()->bound('config') ? (int) config('media.import_cell_max_urls', 20) : 20;
        if ($urls === [] || count($urls) > max(1, $limit)) {
            return null;
        }

        return ['image_url' => reset($urls), 'image_urls' => array_values($urls), 'price' => null, 'is_standard' => true];
    }

    public static function explicitlyAbsent(mixed $value): bool
    {
        return $value === false || in_array(mb_strtolower(CatalogText::plain($value)), ['0', 'false'], true);
    }

    public static function column(int $index): string
    {
        $name = '';
        for ($number = $index + 1; $number > 0; $number = intdiv($number - 1, 26)) {
            $name = chr(65 + ($number - 1) % 26).$name;
        }

        return $name;
    }
}
