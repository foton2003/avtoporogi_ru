<?php

namespace App\Services\Homepage;

use App\Enums\AdminPermission;
use App\Models\HomepageBanner;
use App\Models\User;
use App\Services\Media\MediaFileCleanupService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class HomepageBannersAdminService
{
    private const DIRECTORY = 'uploads/homepage/banners/';

    public function __construct(private MediaFileCleanupService $mediaCleanup) {}

    public function save(User $actor, mixed $rows): void
    {
        if (! $actor->canPerformAdminAction(AdminPermission::ManageHomepageContent)) {
            throw new AuthorizationException('Недостаточно прав для управления баннерами.');
        }
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 30) {
            throw ValidationException::withMessages(['banners' => 'Передайте список не более чем из 30 баннеров.']);
        }

        $before = $this->persistedPaths();
        DB::transaction(function () use ($rows): void {
                $existing = HomepageBanner::query()->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $ids = [];

                foreach ($rows as $position => $row) {
                    $field = "banners.{$position}";
                    if (! is_array($row)) {
                        throw ValidationException::withMessages([$field => 'Некорректная запись баннера.']);
                    }
                    unset($row['_label']);
                    $allowed = ['id', 'title', 'desktop_image_path', 'mobile_image_path', 'alt_text', 'link_url', 'open_in_new_tab', 'is_active'];
                    foreach (array_keys($row) as $key) {
                        if (! in_array($key, $allowed, true)) {
                            throw ValidationException::withMessages(["{$field}.{$key}" => 'Недопустимое поле баннера.']);
                        }
                    }

                    $id = $row['id'] ?? null;
                    if ($id !== null && $id !== '') {
                        if ((! is_int($id) && (! is_string($id) || ! ctype_digit($id))) || (int) $id < 1) {
                            throw ValidationException::withMessages(["{$field}.id" => 'Недопустимый ID баннера.']);
                        }
                        $id = (int) $id;
                        if (in_array($id, $ids, true) || ! $existing->has($id)) {
                            throw ValidationException::withMessages(["{$field}.id" => 'Баннер не найден или указан повторно.']);
                        }
                        $banner = $existing->get($id);
                    } else {
                        $banner = new HomepageBanner;
                    }

                    $data = Validator::make([
                        'title' => $this->trim($row['title'] ?? null),
                        'desktop_image_path' => $this->trim($row['desktop_image_path'] ?? null),
                        'mobile_image_path' => $this->trim($row['mobile_image_path'] ?? null),
                        'alt_text' => $this->trim($row['alt_text'] ?? null),
                        'link_url' => $this->trim($row['link_url'] ?? null),
                        'open_in_new_tab' => $row['open_in_new_tab'] ?? false,
                        'is_active' => $row['is_active'] ?? false,
                    ], [
                        'title' => ['required', 'string', 'max:255'],
                        'desktop_image_path' => ['nullable', 'string', 'max:1024'],
                        'mobile_image_path' => ['nullable', 'string', 'max:1024'],
                        'alt_text' => ['nullable', 'string', 'max:255'],
                        'link_url' => ['nullable', 'string', 'max:2048'],
                        'open_in_new_tab' => ['required', 'boolean'],
                        'is_active' => ['required', 'boolean'],
                    ])->validate();

                    foreach (['title', 'alt_text'] as $textField) {
                        if ($data[$textField] !== null && (str_contains($data[$textField], '<') || str_contains($data[$textField], '>'))) {
                            throw ValidationException::withMessages(["{$field}.{$textField}" => 'HTML в тексте баннера запрещён.']);
                        }
                    }
                    if ($data['is_active'] && $data['desktop_image_path'] === null) {
                        throw ValidationException::withMessages(["{$field}.desktop_image_path" => 'Для активного баннера нужно изображение ПК.']);
                    }
                    foreach (['desktop_image_path', 'mobile_image_path'] as $imageField) {
                        if ($data[$imageField] !== null) {
                            $this->assertImage($data[$imageField], "{$field}.{$imageField}");
                        }
                    }
                    $data['link_url'] = $this->safeLink($data['link_url'], "{$field}.link_url");
                    $data['open_in_new_tab'] = $data['link_url'] !== null && (bool) $data['open_in_new_tab'];
                    $data['is_active'] = (bool) $data['is_active'];

                    $banner->fill([...$data, 'position' => $position])->save();
                    $ids[] = (int) $banner->getKey();
                }

                HomepageBanner::query()->whereNotIn('id', $ids)->delete();
        });

        $after = $this->persistedPaths();
        foreach (array_diff($before, $after) as $path) {
            $this->mediaCleanup->deletePathAfterCommit($path);
        }
        foreach (array_diff($after, $before) as $path) {
            $this->mediaCleanup->deletePathAfterRollback($path);
        }
    }

    private function assertImage(string $path, string $field): void
    {
        if (! str_starts_with($path, self::DIRECTORY) || str_contains($path, '..')
            || str_contains($path, '\\') || str_starts_with($path, '/')) {
            throw ValidationException::withMessages([$field => 'Разрешены только загруженные изображения баннеров.']);
        }
        $disk = Storage::disk('public');
        if (! $disk->exists($path)) {
            throw ValidationException::withMessages([$field => 'Изображение не найдено.']);
        }
        $mime = $disk->mimeType($path);
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)
            || ! in_array(mb_strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp'], true)
            || $disk->size($path) > 10 * 1024 * 1024) {
            throw ValidationException::withMessages([$field => 'Разрешены JPG, PNG, WebP до 10 МБ.']);
        }
    }

    private function safeLink(?string $url, string $field): ?string
    {
        if ($url === null) {
            return null;
        }
        if (str_contains($url, '\\') || preg_match('/[\x00-\x1F\x7F]/', $url)
            || str_starts_with($url, '//')) {
            throw ValidationException::withMessages([$field => 'Недопустимая ссылка.']);
        }
        if (str_starts_with($url, '/')) {
            return $url;
        }
        $scheme = mb_strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (! in_array($scheme, ['http', 'https'], true) || blank(parse_url($url, PHP_URL_HOST))) {
            throw ValidationException::withMessages([$field => 'Используйте внутреннюю /ссылку либо полный URL http/https.']);
        }
        return $url;
    }

    private function trim(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value)) {
            return $value;
        }
        $trimmed = trim($value);
        return $trimmed === '' ? null : $trimmed;
    }

    /** @return list<string> */
    private function persistedPaths(): array
    {
        return HomepageBanner::query()->pluck('desktop_image_path')
            ->merge(HomepageBanner::query()->pluck('mobile_image_path'))
            ->filter(fn (mixed $path): bool => is_string($path) && str_starts_with($path, self::DIRECTORY))
            ->unique()->values()->all();
    }
}
