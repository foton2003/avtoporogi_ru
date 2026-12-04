<?php

use App\Services\Import\CatalogImportCell;

test('one true and HTTP image cells mean product presence', function (mixed $value, bool $present): void {
    $parsed = CatalogImportCell::parse($value);
    expect($parsed !== null)->toBe($present);
    if ($present) {
        expect($parsed['price'])->toBeNull()->and($parsed['image_url'])->toBe(is_string($value) && str_starts_with($value, 'https://') ? $value : null);
    }
})->with([
    [1, true], [1.0, true], ['1', true], ['1.0', true], ['1,00', false], [' 1 ', true],
    [0, false], ['0', false], [null, false], ['', false], ['   ', false],
    ['maver', false], ['abc', false], ['да', false], ['yes', false], ['true', true], [' TrUe ', true],
    [2, false], [-1, false], [1.5, false], ['2000', false], ['1.01', false],
    ['https://example.test/image.jpg', true], [true, true], [false, false],
]);

test('image cells preserve commas inside URLs and the order of trimmed unique URLs', function (): void {
    $a = 'https://images.example.test/photo,w=300,h=200.jpg?keys=a,b%2Cc';
    $b = 'https://images.example.test/second?signature='.str_repeat('a', 1200);
    expect(CatalogImportCell::parse("  $a, $b\n$a  ")['image_urls'])->toBe([$a, $b]);
});

test('invalid image cell mixtures are rejected completely', function (string $value): void {
    expect(CatalogImportCell::parse($value))->toBeNull();
})->with(['https://images.example.test/a.jpg, not a URL', 'https://images.example.test/a.jpg\nfalse',
    'https://images.example.test/a.jpg, ftp://images.example.test/b.jpg', 'https://images.example.test/a.jpg, https://',
    'https://user:pass@images.example.test/a.jpg', 'javascript:alert(1)', 'file:///etc/passwd']);

test('comma with a line break and blank lines are technical separators without losing URL order', function (): void {
    $a = 'https://images.example.test/a.jpg';
    $b = 'https://images.example.test/b.jpg';
    expect(CatalogImportCell::parse("\u{00a0}$a,\r\n$b\n\n$a\u{00a0}")['image_urls'])->toBe([$a, $b]);
});

test('a URL exceeding the existing gallery source URL column is rejected rather than truncated', function (): void {
    expect(CatalogImportCell::parse('https://images.example.test/a?'.str_repeat('x', 2048)))->toBeNull();
});

test('space separated detail URLs are one present product with ordered unique sources', function () {
    $a = 'https://disk.yandex.ru/d/key/Folder/Panel.jpg';
    $b = 'https://images.example.test/other.jpg';
    expect(CatalogImportCell::parse("$a $b\n$a")['image_urls'])->toBe([$a, $b]);
    expect(CatalogImportCell::parse("$a unrelated $b"))->toBeNull();
});
