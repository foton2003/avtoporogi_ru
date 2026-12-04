<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class ImportMediaDirectory
{
    /** Only these two persistent paths; root-run deploy/CLI must never leave root-only directories. */
    public function prepare(): string
    {
        $disk = Storage::disk('public');
        foreach (['catalog', DefaultProductImageService::STORAGE_DIRECTORY] as $relative) {
            $path = $disk->path($relative);
            if (is_link($path)) {
                throw new RuntimeException('Каталог изображений не должен быть символической ссылкой: '.$relative);
            }
            if (! is_dir($path) && ! @mkdir($path, 02775, true) && ! is_dir($path)) {
                throw new RuntimeException('Не удалось создать каталог изображений: '.$relative);
            }
            if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                if (! chown($path, 33) || ! chgrp($path, 33) || ! chmod($path, 02775)) {
                    throw new RuntimeException('Не удалось назначить владельца каталога изображений www-data: '.$relative);
                }
            }
            clearstatcache(true, $path);
            if (! is_writable($path)) {
                throw new RuntimeException('Каталог изображений недоступен для записи. Выполните media:prepare-import-directories при деплое: '.$relative);
            }
        }

        return $disk->path(DefaultProductImageService::STORAGE_DIRECTORY);
    }
}
