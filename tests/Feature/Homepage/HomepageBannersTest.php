<?php

use App\Enums\HomepageSectionCode;
use App\Models\HomepageBanner;
use App\Models\HomepageSection;
use App\Models\User;
use App\Services\Homepage\HomepageBannersAdminService;
use App\Services\SiteContent\SitePageContentAdminService;
use Database\Seeders\HomepageContentSeeder;
use Database\Seeders\ShopSettingsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('public');
    $this->seed([ShopSettingsSeeder::class, HomepageContentSeeder::class]);
});

function bannerImage(string $name): string
{
    $path = "uploads/homepage/banners/{$name}.jpg";
    Storage::disk('public')->put($path, base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAf/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIQAxAAAAF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABBQJ//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAwEBPwF//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPwF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQAGPwJ//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPyF//9oADAMBAAIAAwAAABB//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAwEBPxB//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPxB//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxB//9k='));
    return $path;
}

test('banner schema and fixed section are seeded without changing existing sections', function (): void {
    expect(Schema::hasColumns('homepage_banners', [
        'id', 'desktop_image_path', 'mobile_image_path', 'link_url', 'is_active', 'position',
    ]))->toBeTrue()
        ->and(HomepageSection::query()->ordered()->pluck('code')->map->value->all())->toBe([
            'stories', 'banners', 'vehicle_search', 'category_cards', 'reviews', 'about_metrics',
        ]);
});

test('banner service persists images, drag order, toggles and deletes removed rows', function (): void {
    $admin = User::factory()->admin()->create();
    $service = app(HomepageBannersAdminService::class);
    $one = bannerImage('first');
    $mobile = bannerImage('mobile');
    $two = bannerImage('second');

    $service->save($admin, [
        ['title' => 'Первый', 'desktop_image_path' => $one, 'mobile_image_path' => $mobile,
            'alt_text' => 'Первый баннер', 'link_url' => '/catalog', 'is_active' => true],
        ['title' => 'Второй', 'desktop_image_path' => $two, 'is_active' => false],
    ]);
    $ids = HomepageBanner::query()->ordered()->pluck('id')->all();
    expect(HomepageBanner::query()->count())->toBe(2);

    $service->save($admin, [
        ['id' => $ids[1], 'title' => 'Второй', 'desktop_image_path' => $two, 'is_active' => true],
        ['id' => $ids[0], 'title' => 'Первый', 'desktop_image_path' => $one,
            'mobile_image_path' => $mobile, 'link_url' => '/catalog', 'is_active' => false],
    ]);
    expect(HomepageBanner::query()->ordered()->pluck('id')->all())->toBe([$ids[1], $ids[0]])
        ->and(HomepageBanner::query()->findOrFail($ids[0])->is_active)->toBeFalse();

    $service->save($admin, [[
        'id' => $ids[1], 'title' => 'Второй', 'desktop_image_path' => $two, 'is_active' => true,
    ]]);
    expect(HomepageBanner::query()->count())->toBe(1)
        ->and(HomepageBanner::query()->first()->title)->toBe('Второй');
});

test('homepage renders only active banners and honors the section toggle and responsive media', function (): void {
    $admin = User::factory()->admin()->create();
    app(HomepageBannersAdminService::class)->save($admin, [
        ['title' => 'В каталог', 'desktop_image_path' => bannerImage('desktop'),
            'mobile_image_path' => bannerImage('phone'), 'alt_text' => 'Наш каталог',
            'link_url' => '/catalog', 'is_active' => true],
        ['title' => 'Выключен', 'desktop_image_path' => bannerImage('off'),
            'alt_text' => 'Не показывать этот баннер', 'is_active' => false],
    ]);

    $html = $this->get(route('home'))->assertOk()->getContent();
    expect($html)->toContain('data-homepage-banners')
        ->toContain('uploads/homepage/banners/desktop.jpg')
        ->toContain('uploads/homepage/banners/phone.jpg')
        ->toContain('href="/catalog"')
        ->not->toContain('Не показывать этот баннер')
        ->not->toContain('data-banner-pagination')
        ->not->toContain('data-banner-prev', 'data-banner-next');

    HomepageSection::query()->where('code', HomepageSectionCode::Banners)->update(['is_active' => false]);
    expect($this->get(route('home'))->assertOk()->getContent())->not->toContain('data-homepage-banners');
});

test('banner links and uploads reject malicious input and keep stored rows unchanged', function (): void {
    $admin = User::factory()->admin()->create();
    $service = app(HomepageBannersAdminService::class);
    $path = bannerImage('safe');
    $service->save($admin, [['title' => 'Безопасный', 'desktop_image_path' => $path, 'is_active' => true]]);
    $banner = HomepageBanner::query()->firstOrFail();

    foreach (['javascript:alert(1)', '//example.com', 'ftp://example.com'] as $link) {
        try {
            $service->save($admin, [[
                'id' => $banner->id, 'title' => 'Плохая ссылка', 'desktop_image_path' => $path,
                'link_url' => $link, 'is_active' => true,
            ]]);
            $this->fail('Ожидалась ошибка валидации URL.');
        } catch (ValidationException $exception) {
            expect(HomepageBanner::query()->firstOrFail()->title)->toBe('Безопасный');
        }
    }

    expect(fn () => $service->save($admin, [[
        'id' => $banner->id, 'title' => 'Поддельный файл',
        'desktop_image_path' => 'uploads/homepage/banners/../private.jpg', 'is_active' => true,
    ]]))->toThrow(ValidationException::class);

    expect(fn () => $service->save($admin, [
        ['id' => $banner->id, 'title' => 'A', 'desktop_image_path' => $path, 'is_active' => true],
        ['id' => $banner->id, 'title' => 'B', 'desktop_image_path' => $path, 'is_active' => true],
    ]))->toThrow(ValidationException::class);

    expect(fn () => $service->save(User::factory()->manager()->create(), []))
        ->toThrow(AuthorizationException::class);
});

test('homepage editor includes banner section and allows persisted banner state', function (): void {
    $admin = User::factory()->admin()->create();
    $service = app(SitePageContentAdminService::class);
    $state = $service->homepageState();
    expect($state)->toHaveKeys(['stories_section', 'banners_section', 'banners', 'search_section'])
        ->and($state['banners'])->toBe([]);

    $path = bannerImage('ui');
    $state['banners'] = [[
        'title' => 'Из редактора', 'desktop_image_path' => $path,
        'mobile_image_path' => null, 'link_url' => 'https://example.com/promo',
        'is_active' => true,
    ]];
    $service->saveHomepage($admin, $state);
    expect($service->homepageState()['banners'][0]['title'])->toBe('Из редактора');
});

test('failed banner validation preserves uploaded media for retry', function (): void {
    $admin = User::factory()->admin()->create();
    $service = app(HomepageBannersAdminService::class);
    $image = bannerImage('retry-after-validation');

    $row = [
        'title' => 'Проверка загрузки',
        'desktop_image_path' => $image,
        'link_url' => 'javascript:alert(1)',
        'is_active' => true,
    ];

    expect(fn () => $service->save($admin, [$row]))
        ->toThrow(ValidationException::class);

    expect(Storage::disk('public')->exists($image))->toBeTrue()
        ->and(HomepageBanner::query()->count())->toBe(0);

    $row['link_url'] = '/catalog';

    $service->save($admin, [$row]);

    expect(HomepageBanner::query()->count())->toBe(1)
        ->and(HomepageBanner::query()->first()->desktop_image_path)
        ->toBe($image);
});
