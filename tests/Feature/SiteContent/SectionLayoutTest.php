<?php

use App\Enums\StaticPageCode;
use App\Enums\StaticPageSectionCode;
use App\Models\DeliveryMethodSetting;
use App\Models\HomepageSection;
use App\Models\PaymentMethodSetting;
use App\Models\StaticPage;
use App\Models\StaticPageSection;
use App\Models\User;
use App\Services\SiteContent\SitePageContentAdminService;
use Database\Seeders\CheckoutMethodSettingsSeeder;
use Database\Seeders\FaqSeeder;
use Database\Seeders\HomepageContentSeeder;
use Database\Seeders\ShopSettingsSeeder;
use Database\Seeders\StaticPageContentSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([
        ShopSettingsSeeder::class,
        HomepageContentSeeder::class,
        StaticPageContentSeeder::class,
        CheckoutMethodSettingsSeeder::class,
        FaqSeeder::class,
    ]);
});

test('homepage uses the stored block order and keeps one H1 when search is hidden', function (): void {
    $service = app(SitePageContentAdminService::class);
    $actor = User::factory()->admin()->create();
    $state = $service->homepageState();

    $this->get(route('home'))->assertOk()->assertSeeInOrder(['class="search', 'id="homepage-reviews"'], false);

    $state['section_order'] = array_reverse($state['section_order']);
    $service->saveHomepage($actor, $state);
    $this->get(route('home'))->assertOk()->assertSeeInOrder(['id="homepage-reviews"', 'class="search'], false);

    $before = HomepageSection::query()->ordered()->get()->toArray();
    $service->saveHomepage($actor, $service->homepageState());
    $this->seed(HomepageContentSeeder::class);
    expect(HomepageSection::query()->ordered()->get()->toArray())->toBe($before);

    $state = $service->homepageState();
    $state['search_section']['is_active'] = false;
    $service->saveHomepage($actor, $state);
    $response = $this->get(route('home'))->assertOk()->assertDontSee('class="search"', false);
    expect(substr_count($response->getContent(), '<h1 '))->toBe(1)
        ->and($service->homepageState()['search_section']['title'])->toBe($state['search_section']['title']);
});

test('partner section order and visibility persist without removing the block content or inquiry', function (): void {
    $service = app(SitePageContentAdminService::class);
    $actor = User::factory()->admin()->create();
    $state = $service->partnersState();
    $originalContent = $state['about'];

    $this->get(route('partners'))->assertSeeInOrder(['partners-page__coop', 'partners-page__about-title'], false);
    [$state['section_layout'][1], $state['section_layout'][2]] = [$state['section_layout'][2], $state['section_layout'][1]];
    $service->savePartners($actor, $state);
    $this->get(route('partners'))->assertSeeInOrder(['partners-page__about-title', 'partners-page__coop'], false);

    $state = $service->partnersState();
    $state['section_layout'][1]['is_active'] = false;
    $service->savePartners($actor, $state);
    $this->seed(StaticPageContentSeeder::class);
    expect($service->partnersState())->toBe($state);

    $response = $this->get(route('partners'))
        ->assertOk()
        ->assertDontSee('partners-page__about-title', false)
        ->assertSee('Заявка на сотрудничество');
    expect(substr_count($response->getContent(), '<h1 '))->toBe(1)
        ->and($service->partnersState()['about'])->toBe($originalContent);

    $state['section_layout'][1]['is_active'] = true;
    $service->savePartners($actor, $state);
    $this->get(route('partners'))->assertSeeInOrder(['partners-page__about-title', 'partners-page__coop'], false);
});

test('fixed and foreign blocks, duplicates and unauthorized writes are rejected', function (): void {
    $service = app(SitePageContentAdminService::class);
    $actor = User::factory()->admin()->create();
    $initial = $service->aboutState();
    $heroId = StaticPageSection::query()->where('code', StaticPageSectionCode::AboutHero)->value('id');
    $foreignId = StaticPageSection::query()->where('code', StaticPageSectionCode::HowSteps)->value('id');

    foreach ([$heroId, $foreignId, $initial['section_layout'][1]['id']] as $id) {
        $state = $initial;
        $state['section_layout'][0]['is_active'] = false;
        $state['section_layout'][2]['id'] = $id;
        expect(fn () => $service->saveAbout($actor, $state))->toThrow(ValidationException::class);
        expect($service->aboutState())->toBe($initial);
    }

    $state = $initial;
    $state['section_layout'][0]['is_active'] = false;
    expect(fn () => $service->saveAbout(User::factory()->manager()->create(), $state))
        ->toThrow(AuthorizationException::class);
    expect($service->aboutState())->toBe($initial);

    $state['section_layout'][0]['is_active'] = 'false';
    expect(fn () => $service->saveAbout($actor, $state))->toThrow(ValidationException::class);
    expect($service->aboutState())->toBe($initial);
});

test('about keeps its first screen and how can hide the step sequence without changing its contents', function (): void {
    $service = app(SitePageContentAdminService::class);
    $actor = User::factory()->admin()->create();
    $about = $service->aboutState();
    $about['section_layout'] = array_reverse($about['section_layout']);
    $about['section_layout'][1]['is_active'] = false;
    $service->saveAbout($actor, $about);
    $this->get(route('about'))->assertOk()
        ->assertSeeInOrder(['class="about-hero__title"', 'class="about-goal"', 'class="about-metrics"'], false)
        ->assertDontSee('class="about-tech"', false);

    $how = $service->howState();
    $how['section_layout'][0]['is_active'] = false;
    $service->saveHow($actor, $how);
    $this->get(route('how'))->assertOk()
        ->assertSee('Как мы работаем')
        ->assertDontSee('class="how-page__step"', false);

    $how['section_layout'][0]['is_active'] = true;
    $service->saveHow($actor, $how);
    expect($service->howState()['steps'])->toBe($how['steps']);
    $this->get(route('how'))->assertSee('class="how-page__step"', false);
});

test('payment card layout is independent of checkout and rejects unknown codes', function (): void {
    $service = app(SitePageContentAdminService::class);
    $actor = User::factory()->admin()->create();
    $payment = $service->paymentState();
    $checkout = fn (): array => [
        PaymentMethodSetting::query()->ordered()->get()->toArray(),
        DeliveryMethodSetting::query()->ordered()->get()->toArray(),
    ];
    $before = $checkout();
    $payment['section_layout'] = array_reverse($payment['section_layout']);
    $payment['section_layout'][1]['is_active'] = false;
    $service->savePayment($actor, $payment);

    $this->get(route('payment'))->assertOk()
        ->assertSeeInOrder(['Доставка транспортной компанией', 'Наличный расчет'])
        ->assertDontSee('Безналичный расчёт');
    $this->seed(StaticPageContentSeeder::class);
    expect($service->paymentState())->toBe($payment)
        ->and($checkout())->toBe($before);

    $page = StaticPage::query()->where('code', StaticPageCode::Payment)->firstOrFail();
    $saved = $page->section_layout;
    $service->savePayment($actor, $service->paymentState());
    expect($page->refresh()->section_layout)->toBe($saved);

    $payment['section_layout'][0]['code'] = 'pickup';
    expect(fn () => $service->savePayment($actor, $payment))->toThrow(ValidationException::class);
    expect($page->refresh()->section_layout)->toBe($saved)
        ->and($checkout())->toBe($before);

    $payment = $service->paymentState();
    $payment['section_layout'][1]['is_active'] = true;
    $service->savePayment($actor, $payment);
    $this->get(route('payment'))->assertSeeInOrder([
        'Доставка транспортной компанией', 'Безналичный расчёт', 'Наличный расчет',
    ]);
});

test('FAQ uses ordered visible categories and preserves their questions on hide', function (): void {
    $service = app(SitePageContentAdminService::class);
    $actor = User::factory()->admin()->create();
    $state = $service->faqState();
    $state['categories'] = array_reverse($state['categories']);
    $visible = $state['categories'][0];
    $hidden = $state['categories'][1];
    $state['categories'][1]['is_active'] = false;

    $service->saveFaq($actor, $state);
    $this->get(route('faq'))->assertOk()
        ->assertSee($visible['title'])
        ->assertDontSee($hidden['title']);
    expect($service->faqState()['categories'][1]['items'])->toBe($hidden['items']);
});
