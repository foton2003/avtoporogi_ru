<?php

namespace Database\Seeders;

use App\Enums\NavigationLinkType;
use App\Enums\NavigationZone;
use App\Models\ShopSetting;
use App\Models\SiteNavigationItem;
use App\Services\Settings\ShopSettingsService;
use Database\Seeders\Concerns\FillsMissingSeederAttributes;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

class ShopSettingsSeeder extends Seeder
{
    use FillsMissingSeederAttributes;

    private const NAVIGATION = [
        'partners' => ['zone' => NavigationZone::HeaderTop, 'title' => 'Партнёрам', 'route_name' => 'partners', 'position' => 10],
        'how' => ['zone' => NavigationZone::HeaderTop, 'title' => 'Как мы работаем', 'route_name' => 'how', 'position' => 20],
        'catalog' => ['zone' => NavigationZone::HeaderMain, 'title' => 'Каталог', 'route_name' => 'catalog.index', 'position' => 10],
        'header-reviews' => ['zone' => NavigationZone::HeaderMain, 'title' => 'Отзывы', 'link_type' => NavigationLinkType::Anchor, 'url' => '#homepage-reviews', 'position' => 20],
        'header-contacts' => ['zone' => NavigationZone::HeaderMain, 'title' => 'Контакты', 'link_type' => NavigationLinkType::Anchor, 'url' => '#footer-contacts', 'position' => 30],
        'about' => ['zone' => NavigationZone::FooterAbout, 'title' => 'О нас', 'route_name' => 'about', 'position' => 10],
        'faq' => ['zone' => NavigationZone::FooterAbout, 'title' => 'Вопросы и ответы', 'route_name' => 'faq', 'position' => 20],
        'payment' => ['zone' => NavigationZone::FooterDocuments, 'title' => 'Оплата и доставка', 'route_name' => 'payment', 'position' => 10],
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            $settings = ShopSetting::query()->firstOrNew(['singleton_key' => ShopSetting::SINGLETON_KEY]);
            $defaults = ShopSettingsService::defaults();
            unset($defaults['singleton_key']);
            $this->fillMissing($settings, $defaults)->save();

            foreach (self::NAVIGATION as $code => $definition) {
                if (isset($definition['route_name']) && ! Route::has($definition['route_name'])) {
                    continue;
                }

                $item = SiteNavigationItem::query()->firstOrNew(['code' => $code]);

                $this->fillMissing($item, [
                    'zone' => $definition['zone'],
                    'title' => $definition['title'],
                    'link_type' => $definition['link_type'] ?? NavigationLinkType::Route,
                    'route_name' => $definition['route_name'] ?? null,
                    'url' => $definition['url'] ?? null,
                    'open_in_new_tab' => false,
                    'is_active' => true,
                    'position' => $definition['position'],
                ])->save();
            }
        });
    }
}
