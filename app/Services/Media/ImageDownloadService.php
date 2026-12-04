<?php

namespace App\Services\Media;

use App\Data\ProcessedImage;
use App\Models\VehicleGeneration;
use DOMDocument;
use DOMXPath;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

class ImageDownloadService
{
    public const USER_AGENT = 'DvashopImageImporter/1.0';

    public function __construct(private readonly ImageProcessingService $images) {}

    public function download(string $url, string $profile, string $directory): ProcessedImage
    {
        if ($profile === 'vehicle_image') {
            throw new InvalidArgumentException('Для автоматической фотографии автомобиля нужен контекст поколения: downloadVehicle().');
        }
        if (! $this->isHttpUrl($url)) {
            throw new InvalidArgumentException('Некорректный URL изображения.');
        }

        $downloadUrl = $this->resolvePublicDiskUrl($this->resolveGoogleDriveUrl($url));
        $response = $this->fetch($downloadUrl);
        if (strtolower((string) parse_url($url, PHP_URL_HOST)) === 'drive.google.com'
            && str_contains(strtolower((string) $response->header('Content-Type')), 'text/html')) {
            throw new RuntimeException('Google Drive вернул HTML вместо изображения: доступ закрыт или требуется неподдерживаемое подтверждение скачивания.');
        }
        if (str_contains((string) $response->header('Content-Type'), 'text/html')) {
            $downloadUrl = $this->pageImageUrl($response->body(), $url);
            $response = $this->fetch($downloadUrl);
        }

        if (! $response->successful()) {
            throw new RuntimeException('Не удалось скачать изображение. HTTP '.$response->status());
        }

        $contentType = $response->header('Content-Type');
        if (is_string($contentType) && str_contains($contentType, ';')) {
            $contentType = trim(strtok($contentType, ';'));
        }

        $body = $response->body();
        $dimensions = @getimagesizefromstring($body);
        if ($dimensions && (int) config('media.max_source_pixels', 16000000) < $dimensions[0] * $dimensions[1]) {
            throw new RuntimeException('Изображение превышает предел количества пикселей.');
        }

        return $this->images->processBinary(
            contents: $body,
            originalName: basename(parse_url($downloadUrl, PHP_URL_PATH) ?: 'remote-image'),
            contentType: is_string($contentType) ? $contentType : null,
            profile: $profile,
            directory: $directory,
            originalUrl: $url,
        );
    }

    /** Every candidate is screened before any public file is written. */
    public function downloadVehicle(VehicleGeneration $generation, string $url, string $directory, bool $refresh = false): ProcessedImage
    {
        $quality = app(VehicleImageQuality::class);
        $reasons = [];
        $rejected = false;
        $localWork = false;
        try {
            if (! $this->isHttpUrl($url)) {
                throw new InvalidArgumentException('Некорректный URL фотографии.');
            }
            $resolved = $this->resolvePublicDiskUrl($this->resolveGoogleDriveUrl($url));
            if ($this->obviousNonPhotoUrl($resolved)) {
                throw new VehicleImageNotFound('Источник указывает на логотип, рекламу или заглушку.');
            }
            $response = $this->fetchVehicle($resolved);
            if (! $response->successful()) {
                throw new VehicleImageNotFound('Источник фотографии вернул HTTP '.$response->status(), outcome: 'absent');
            }
            $pageUrl = $response->effectiveUri() ? (string) $response->effectiveUri() : $resolved;
            $candidates = str_contains(strtolower((string) $response->header('Content-Type')), 'text/html')
                ? $this->vehiclePageImages($response->body(), $pageUrl, $generation) : [$resolved];
            foreach (array_slice($candidates, 0, min(3, (int) config('vehicle_images.max_candidates'))) as $candidate) {
                $localWork = false;
                try {
                    if ($this->obviousNonPhotoUrl($candidate)) {
                        $reasons[] = 'non_photo_url';
                        $rejected = true;

                        continue;
                    }
                    $image = $candidate === $resolved ? $response : $this->fetchVehicle($candidate);
                    if ($image->effectiveUri() && $this->obviousNonPhotoUrl((string) $image->effectiveUri())) {
                        $reasons[] = 'non_photo_redirect';
                        $rejected = true;

                        continue;
                    }
                    $bytes = $image->body();
                    if (! $image->successful()) {
                        $reasons[] = 'HTTP '.$image->status();

                        continue;
                    }
                    $localWork = true;
                    $assessment = $quality->assess($generation, $bytes, refresh: $refresh);
                    if ($assessment['state'] !== 'accepted') {
                        $reasons[] = $assessment['state'].':'.$assessment['reason'];
                        $rejected = true;

                        continue;
                    }
                    $processed = $this->images->processBinary($bytes, basename((string) parse_url($candidate, PHP_URL_PATH)),
                        $image->header('Content-Type'), 'vehicle_image', $directory, $url);
                    try {
                        $quality->inherit($generation, $bytes, Storage::disk($processed->disk)->get($processed->path),
                            ['source_url' => $url, 'page_url' => $pageUrl, 'image_url' => $candidate]);
                    } catch (\Throwable $e) {
                        app(MediaFileCleanupService::class)->deleteProcessedImage($processed);
                        throw $e;
                    }

                    return $processed;
                } catch (\Throwable $e) {
                    if ($refresh && $localWork) {
                        throw $e;
                    }
                    $reasons[] = 'candidate_unavailable_or_invalid:'.get_class($e).':'.mb_substr($e->getMessage(), 0, 240);
                    // One failed candidate cannot approve another; every image is verified separately.
                }
            }
        } catch (\Throwable $e) {
            if ($refresh && $localWork) {
                throw $e;
            }
            if ($e instanceof VehicleImageNotFound) {
                throw $e;
            }
            throw new VehicleImageNotFound('Источник не дал подтверждённой фотографии автомобиля.', previous: $e, outcome: 'absent');
        }

        throw new VehicleImageNotFound('Достоверно подходящая фотография не найдена: '.implode(', ', array_unique($reasons ?: ['no_supported_photo_candidates'])), outcome: $rejected ? 'rejected' : 'absent');
    }

    private function fetchVehicle(string $url): Response
    {
        return $this->fetch($url);
    }

    private function vehiclePageImages(string $html, string $source, VehicleGeneration $g): array
    {
        // Source access policy is separate from relevance. An allowed host never approves pixels.
        if (! in_array(strtolower((string) parse_url($source, PHP_URL_HOST)), ['auto.ru', 'www.drom.ru', 'drom.ru', 'auto.mail.ru', 'wroom.ru', 'quto.ru'], true)) {
            return [];
        }
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);
            $g->loadMissing('model.make');
            $context = mb_strtolower(urldecode($source).' '.$xpath->evaluate('string(//title)').' '.$xpath->evaluate('string(//meta[@property="og:title"]/@content)'));
            $caption = $xpath->evaluate('string(//title)').' '.$xpath->evaluate('string(//meta[@property="og:title"]/@content)');
            if (preg_match('/\b((?:19|20)\d{2})\s*[-–—]\s*((?:19|20)\d{2})\b/u', $caption, $pageYears)
                && preg_match('/\b((?:19|20)\d{2})\s*[-–—]\s*((?:19|20)\d{2})\b/u', (string) $g->years_label, $vehicleYears)
                && ((int) $pageYears[2] < (int) $vehicleYears[1] || (int) $pageYears[1] > (int) $vehicleYears[2])) {
                return [];
            }
            // Generic site/search pages must not lend their social-sharing image to a vehicle.
            $model = mb_strtolower((string) $g->model?->title);
            $make = mb_strtolower((string) $g->model?->make?->title);
            $matches = static fn (string $text, string $term): bool => $term !== ''
                && (bool) preg_match('/(?<![\\pL\\pN])'.preg_quote($term, '/').'(?![\\pL\\pN])/u', $text);
            $pageMatches = $matches($context, $model) && $matches($context, $make);
            $urls = [];
            $walk = function ($node) use (&$walk, &$urls, $pageMatches, $model, $make, $matches): void {
                if (! is_array($node)) {
                    return;
                }
                $description = mb_strtolower(json_encode([$node['name'] ?? '', $node['brand'] ?? '', $node['model'] ?? '', $node['description'] ?? ''], JSON_UNESCAPED_UNICODE));
                if (array_intersect((array) ($node['@type'] ?? []), ['Car', 'Vehicle'])
                    && ($pageMatches || ($matches($description, $model) && $matches($description, $make)) || config('vehicle_images.verifier_url'))) {
                    $images = $node['image'] ?? [];
                    if (is_string($images) || isset($images['url']) || isset($images['contentUrl'])) {
                        $images = [$images];
                    }
                    foreach ((array) $images as $image) {
                        $urls[] = is_array($image) ? ($image['url'] ?? $image['contentUrl'] ?? '') : $image;
                    }
                }
                foreach ($node as $child) {
                    if (is_array($child)) {
                        $walk($child);
                    }
                }
            };
            foreach ($xpath->query('//script[@type="application/ld+json"]') as $node) {
                $walk(json_decode($node->textContent, true));
            }
            $g->loadMissing('model');
            foreach ($xpath->query('//img[@src]') as $node) {
                $alt = mb_strtolower($node->getAttribute('alt'));
                if ($matches($alt, $model) && ($pageMatches || $matches($alt, $make))) {
                    $urls[] = $node->getAttribute('src');
                }
            }
            if ($pageMatches) {
                foreach ($xpath->query('//meta[@property="og:image" or @name="twitter:image"]/@content') as $node) {
                    $urls[] = $node->nodeValue;
                }
            }
            $out = [];
            foreach ($urls as $candidate) {
                if (! is_string($candidate) || trim($candidate) === '') {
                    continue;
                }
                $absolute = (string) UriResolver::resolve(new Uri($source), new Uri($candidate));
                if ($this->isHttpUrl($absolute)) {
                    $out[] = $absolute;
                }
            }

            return array_values(array_unique($out));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** Product downloads: validate and pin every HTTP hop, including HTML/disk-derived image URLs. */
    private function fetch(string $url): Response
    {
        $deadline = hrtime(true) + 20_000_000_000;
        $limit = (int) config('media.max_source_size');
        for ($hop = 0; $hop <= 3; $hop++) {
            if (! $this->isHttpUrl($url) || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null) {
                throw new InvalidArgumentException('Недопустимый URL изображения.');
            }
            $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
            $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->resolveImageHost($host);
            if ($ips === []) {
                throw new InvalidArgumentException('Не удалось определить публичный адрес изображения.');
            }
            foreach ($ips as $ip) {
                if (! $this->publicImageAddress($ip)) {
                    throw new InvalidArgumentException('Внутренние и непубличные адреса изображений запрещены.');
                }
            }
            // Validate ALL answers above, then try the first pin and at most two IPv4 fallbacks.
            // A bad answer must never be hidden by a working public fallback.
            $addresses = array_slice(array_values(array_unique([$ips[0], ...array_filter($ips,
                fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))])), 0, 3);
            $port = parse_url($url, PHP_URL_PORT) ?? (strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https' ? 443 : 80);
            foreach ($addresses as $index => $address) {
                $remaining = ($deadline - hrtime(true)) / 1e9;
                if ($remaining <= 0) {
                    throw new RuntimeException('Превышено время скачивания изображения.');
                }
                $hasFallback = isset($addresses[$index + 1]);
                $pin = str_contains($address, ':') ? '['.$address.']' : $address;
                try {
                    $response = Http::withUserAgent(self::USER_AGENT)->connectTimeout(min(3, $remaining))
                        ->timeout($hasFallback ? min(8, $remaining) : $remaining)
                        ->retry(2, 300, function ($error, $request) use ($hasFallback, $deadline): bool {
                            $budget = ($deadline - hrtime(true)) / 1e9 - 0.3;
                            if ($budget <= 0) {
                                return false;
                            }
                            $request->connectTimeout(min(3, $budget))->timeout($hasFallback ? min(8, $budget) : $budget);

                            return ($error instanceof ConnectionException && ! $hasFallback)
                                || ($error instanceof RequestException && ($error->response->status() === 429
                                    || ($error->response->status() >= 500 && ! $hasFallback)));
                        })
                        ->withOptions(['allow_redirects' => false, 'proxy' => '', 'idn_conversion' => false,
                            'curl' => [CURLOPT_IPRESOLVE => str_contains($address, ':') ? CURL_IPRESOLVE_V6 : CURL_IPRESOLVE_V4]
                                + (filter_var($host, FILTER_VALIDATE_IP) ? [] : [CURLOPT_RESOLVE => [$host.':'.$port.':'.$pin]]),
                            'progress' => static function ($total, $downloaded) use ($limit): void {
                                if ($total > $limit || $downloaded > $limit) {
                                    throw new RuntimeException('Источник изображения слишком большой.');
                                }
                            }])->get($url);
                    break;
                } catch (RequestException $error) {
                    if (! $hasFallback || $error->response->status() < 500) {
                        throw $error;
                    }
                    // A failed CDN route may answer 5xx; try another validated pin, never accept its body.
                } catch (ConnectionException $error) {
                    if (! $hasFallback) {
                        throw $error;
                    }
                }
            }
            if (strlen($response->body()) > $limit) {
                throw new RuntimeException('Источник изображения слишком большой.');
            }
            if (! in_array($response->status(), [301, 302, 303, 307, 308], true)) {
                return $response;
            }
            $location = $response->header('Location');
            if (! is_string($location) || $location === '') {
                throw new RuntimeException('Перенаправление изображения не содержит адреса.');
            }
            $url = (string) UriResolver::resolve(new Uri($url), new Uri($location));
        }
        throw new RuntimeException('Слишком много перенаправлений изображения.');
    }

    /** Isolated in tests: no real DNS/network access is needed for image fakes. */
    protected function resolveImageHost(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        return array_values(array_unique(array_filter(array_map(fn ($r) => $r['ip'] ?? $r['ipv6'] ?? null, $records ?: []))));
    }

    private function publicImageAddress(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        if (str_contains($ip, ':')) {
            $binary = inet_pton($ip);

            // Global unicast only; exclude documentation and transition/tunnel prefixes.
            return (ord($binary[0]) & 0xE0) === 0x20
                && ! str_starts_with(bin2hex($binary), '20010db8')
                && ! str_starts_with(bin2hex($binary), '20010000')
                && ! str_starts_with(bin2hex($binary), '2002');
        }
        $n = (int) sprintf('%u', ip2long($ip));
        foreach ([['100.64.0.0', 10], ['192.0.0.0', 24], ['192.0.2.0', 24], ['198.18.0.0', 15],
            ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4]] as [$base, $bits]) {
            $mask = (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
            if (($n & $mask) === (ip2long($base) & $mask)) {
                return false;
            }
        }

        return true;
    }

    /** Public metadata is resolved only by image workers, never by preview. */
    public function productImageSources(string $url): array
    {
        $ref = $this->publicDiskReference($url);
        if ($ref === null || ($ref['path'] === null && str_contains($ref['public_key'], '/i/'))) {
            return ['urls' => [$url], 'warnings' => []];
        }
        $seed = $this->diskMetadata($ref);
        if (($seed['type'] ?? null) !== 'file' || ! in_array($seed['mime_type'] ?? '', config('media.allowed_mimes'), true)) {
            throw new RuntimeException('Ссылка Диска не указывает на поддерживаемый файл изображения.');
        }
        if ($ref['path'] === null) {
            return ['urls' => [$url], 'warnings' => []];
        }
        $name = basename($ref['path']);
        if (($seed['name'] ?? null) !== $name) {
            throw new RuntimeException('Метаданные Диска не подтверждают имя исходного файла.');
        }
        $warnings = [];
        $urls = [$this->diskFileUrl($ref, $ref['path'])];
        $parent = dirname($ref['path']);
        $stem = pathinfo($name, PATHINFO_FILENAME);
        $base = preg_replace('/_(?:[2-9]|[1-9][0-9]+)$/u', '', $stem);
        $members = [];
        try {
            $limit = max(1, min(500, (int) config('media.yandex_directory_limit', 500)));
            $directory = $ref;
            $directory['path'] = $parent;
            $items = [];
            for ($offset = 0; $offset < $limit; $offset += 100) {
                $page = $this->diskMetadata($directory, ['limit' => min(100, $limit - $offset), 'offset' => $offset]);
                if (($page['type'] ?? '') !== 'dir' || ! is_array($page['_embedded']['items'] ?? null)) {
                    throw new RuntimeException('API не подтвердил содержимое родительской папки.');
                }
                $items = [...$items, ...$page['_embedded']['items']];
                if (count($items) >= (int) ($page['_embedded']['total'] ?? PHP_INT_MAX)) {
                    break;
                }
                if (count($page['_embedded']['items']) === 0) {
                    throw new RuntimeException('Неполная страница метаданных папки.');
                }
            }
            if (count($items) < (int) ($page['_embedded']['total'] ?? PHP_INT_MAX)) {
                $warnings[] = 'Достигнут предел просмотра метаданных папки; дополнительные изображения не определены.';

                return ['urls' => $urls, 'warnings' => $warnings];
            }
            foreach ($items as $item) {
                if (($item['type'] ?? '') !== 'file' || ! in_array($item['mime_type'] ?? '', config('media.allowed_mimes'), true)) {
                    continue;
                }
                $itemName = $item['name'] ?? '';
                $path = $parent === '/' ? '/'.$itemName : $parent.'/'.$itemName;
                if (($item['path'] ?? '') !== $path || basename($itemName) !== $itemName) {
                    continue;
                }
                $fileRef = ['public_key' => $ref['public_key'], 'path' => $path];
                $metadataUrl = 'https://cloud-api.yandex.net/v1/disk/public/resources?'.http_build_query($fileRef);
                Cache::put('import:disk:meta:'.hash('sha256', $metadataUrl), $item, 300);
                $itemStem = pathinfo($itemName, PATHINFO_FILENAME);
                if ($itemStem === $base) {
                    $index = 1;
                } elseif (preg_match('/^'.preg_quote($base, '/').'_((?:[2-9]|[1-9][0-9]+))$/u', $itemStem, $match)) {
                    $index = (int) $match[1];
                } else {
                    continue;
                }
                $members[$index][] = $path;
            }
            // A numbered name alone cannot prove a series without its unnumbered base.
            if (count($members[1] ?? []) !== 1) {
                $warnings[] = 'Нет единственного базового имени серии; сохранён только исходный файл.';

                return ['urls' => $urls, 'warnings' => $warnings];
            }
            if (! in_array($ref['path'], array_merge(...array_values($members)), true)) {
                $warnings[] = 'Список папки не подтверждает исходный файл; сохранён только исходный файл.';

                return ['urls' => $urls, 'warnings' => $warnings];
            }
            ksort($members, SORT_NUMERIC);
            $urls = []; // A proven series always starts at its base, even if Excel points at _2/_3.
            $max = max(1, min(20, (int) config('media.yandex_series_max_images', 20)));
            foreach ($members as $paths) {
                if (count($paths) !== 1) {
                    $warnings[] = 'Неоднозначный номер серии: дополнительные файлы с этим номером пропущены.';

                    if (! in_array($ref['path'], $paths, true)) {
                        continue;
                    }
                    $paths = [$ref['path']]; // Keep the explicitly confirmed seed, not an ambiguous neighbour.
                }
                $candidate = $this->diskFileUrl($ref, $paths[0]);
                if (! in_array($candidate, $urls, true)) {
                    if (count($urls) >= $max) {
                        $warnings[] = 'Достигнут предел количества изображений серии.';
                        break;
                    }
                    $urls[] = $candidate;
                }
            }
        } catch (\Throwable $e) {
            $warnings[] = 'Не удалось доказать дополнительные изображения: '.$e->getMessage();
        }

        return ['urls' => $urls, 'warnings' => $warnings];
    }

    private function publicDiskReference(string $url): ?array
    {
        if (! in_array(strtolower((string) parse_url($url, PHP_URL_HOST)), ['yadi.sk', 'disk.yandex.ru', 'disk.yandex.com'], true)) {
            return null;
        }
        if (! $this->isHttpUrl($url) || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null
            || parse_url($url, PHP_URL_PORT) !== null
            || ! preg_match('~^/([id])/([^/]+)(/.*)?$~', (string) parse_url($url, PHP_URL_PATH), $match)) {
            throw new InvalidArgumentException('Некорректная публичная ссылка Диска.');
        }
        $path = isset($match[3]) ? rawurldecode($match[3]) : null;
        if ($path !== null && (str_contains($path, chr(92)) || preg_match('~(?:^|/)\.{1,2}(?:/|$)|[\x00-\x1f\x7f]~', $path))) {
            throw new InvalidArgumentException('Некорректный путь публичного файла Диска.');
        }

        return ['public_key' => 'https://'.strtolower(parse_url($url, PHP_URL_HOST)).'/'.$match[1].'/'.$match[2], 'path' => $path];
    }

    private function diskFileUrl(array $ref, string $path): string
    {
        return $ref['public_key'].implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    private function diskMetadata(array $ref, array $extra = []): array
    {
        $query = array_filter($ref, fn ($value) => $value !== null) + $extra;
        $url = 'https://cloud-api.yandex.net/v1/disk/public/resources?'.http_build_query($query);

        return Cache::remember('import:disk:meta:'.hash('sha256', $url), 300, function () use ($url): array {
            $response = $this->fetch($url);
            if (! $response->successful() || ! is_array($response->json())) {
                throw new RuntimeException('Метаданные Диска недоступны. HTTP '.$response->status());
            }

            return $response->json();
        });
    }

    /** Resolve only standard public file links; fetch() still validates every destination. */
    private function resolveGoogleDriveUrl(string $url): string
    {
        if (strtolower((string) parse_url($url, PHP_URL_HOST)) !== 'drive.google.com'
            || ! preg_match('~^/file/d/([A-Za-z0-9_-]+)/view/?$~D', (string) parse_url($url, PHP_URL_PATH), $match)) {
            return $url;
        }
        // Never erase unsafe authority components by rebuilding a URL.
        if (! $this->isHttpUrl($url) || parse_url($url, PHP_URL_USER) !== null
            || parse_url($url, PHP_URL_PASS) !== null || parse_url($url, PHP_URL_PORT) !== null) {
            throw new InvalidArgumentException('Некорректная публичная ссылка Google Drive.');
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        foreach ($query as $value) {
            if (! is_string($value)) {
                throw new InvalidArgumentException('Некорректные параметры публичной ссылки Google Drive.');
            }
        }
        // Path identity wins over conflicting query parameters; resourcekey and sharing parameters survive.
        $query = ['export' => 'download', 'id' => $match[1]] + $query;

        return 'https://drive.google.com/uc?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private function resolvePublicDiskUrl(string $url): string
    {
        $ref = $this->publicDiskReference($url);
        if ($ref === null) {
            return $url;
        }
        if (str_contains($ref['public_key'], '/d/') && ($this->diskMetadata($ref)['type'] ?? '') !== 'file') {
            throw new RuntimeException('Папка Диска не является источником изображения; ZIP не скачивается.');
        }
        $query = array_filter($ref, fn ($value) => $value !== null);
        $response = $this->fetch('https://cloud-api.yandex.net/v1/disk/public/resources/download?'.http_build_query($query));
        $href = $response->json('href');
        if (! $response->successful() || ! is_string($href) || ! $this->isHttpUrl($href)) {
            throw new RuntimeException('Не удалось получить файл по публичной ссылке Яндекс Диска. HTTP '.$response->status());
        }

        return $href;
    }

    private function pageImageUrl(string $html, string $source): string
    {
        $host = strtolower((string) parse_url($source, PHP_URL_HOST));
        if (! in_array($host, ['auto.ru', 'www.drom.ru', 'drom.ru', 'auto.mail.ru', 'wroom.ru', 'quto.ru'], true)) {
            throw new InvalidArgumentException('Ссылка ведёт на страницу, а не на изображение.');
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $image = (new DOMXPath($document))->evaluate('string(//meta[@property="og:image"]/@content)');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (! is_string($image) || ! $this->isHttpUrl($image)) {
            throw new RuntimeException('На странице автомобиля не найдена ссылка на изображение.');
        }

        return $image;
    }

    private function isHttpUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    private function obviousNonPhotoUrl(string $url): bool
    {
        $path = mb_strtolower(urldecode((string) parse_url($url, PHP_URL_PATH)));

        return (bool) preg_match('~(?:^|[/_.-])(logo|favicon|placeholder|no[_-]?photo|no[_-]?image|banner|captcha|advert|sprite|og[_-]?default)(?:[/_.-]|$)~u', $path);
    }
}
