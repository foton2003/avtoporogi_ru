<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        foreach ([
            ['code' => 'header-reviews', 'title' => 'Отзывы', 'url' => '#homepage-reviews', 'position' => 20],
            ['code' => 'header-contacts', 'title' => 'Контакты', 'url' => '#footer-contacts', 'position' => 30],
        ] as $item) {
            DB::table('site_navigation_items')->insertOrIgnore([
                'code' => $item['code'],
                'zone' => 'header_main',
                'title' => $item['title'],
                'link_type' => 'anchor',
                'route_name' => null,
                'url' => $item['url'],
                'open_in_new_tab' => false,
                'is_active' => true,
                'position' => $item['position'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Remove only untouched default records. Do not remove manually edited menu links.
        foreach ([
            'header-reviews' => ['Отзывы', '#homepage-reviews', 20],
            'header-contacts' => ['Контакты', '#footer-contacts', 30],
        ] as $code => [$title, $url, $position]) {
            DB::table('site_navigation_items')
                ->where('code', $code)
                ->where('zone', 'header_main')
                ->where('link_type', 'anchor')
                ->where('title', $title)
                ->where('url', $url)
                ->where('position', $position)
                ->where('is_active', true)
                ->where('open_in_new_tab', false)
                ->delete();
        }
    }
};
