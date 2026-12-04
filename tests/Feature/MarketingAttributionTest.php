<?php

use App\Enums\DeliveryMethod;
use App\Enums\DeliveryPriceMode;
use App\Enums\PaymentMethod;
use App\Enums\StorefrontInquiryType;
use App\Events\OrderCreated;
use App\Events\StorefrontInquiryCreated;
use App\Listeners\SendInquiryToBitrix;
use App\Listeners\SendOrderToBitrix;
use App\Models\Cart;
use App\Models\DeliveryMethodSetting;
use App\Models\Order;
use App\Models\PaymentMethodSetting;
use App\Models\ProductVariant;
use App\Models\StorefrontInquiry;
use App\Services\Analytics\MarketingAttribution;
use App\Services\CartManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite(); // Test-only: the isolated Docker runner has no frontend build artifacts.
    Event::fake([StorefrontInquiryCreated::class, OrderCreated::class]);
});

test('first ad landing survives navigation, becomes inquiry snapshot and reaches Bitrix standard UTM fields', function (): void {
    $this->get('/about?utm_source=yandex&utm_medium=cpc&utm_campaign=parts_2026&yclid=1234567890123456789')->assertOk();
    $this->get('/faq?utm_source=google')->assertOk();
    $this->postJson(route('storefront.inquiries.store'), [
        'type' => StorefrontInquiryType::GeneralConsultation->value,
        'name' => 'Test Customer',
        'phone' => '+79990000000',
        'source_code' => 'faq',
    ])->assertCreated();

    $inquiry = StorefrontInquiry::query()->sole();
    expect($inquiry->source_url)->toBe(route('faq'))
        ->and($inquiry->marketing_attribution)->toMatchArray([
            'utm_source' => 'yandex',
            'utm_medium' => 'cpc',
            'utm_campaign' => 'parts_2026',
            'yclid' => '1234567890123456789',
        ]);

    config()->set([
        'shop.inquiries.bitrix_enabled' => true,
        'shop.bitrix.webhook_url' => 'https://bitrix.example.test/rest/1/test',
    ]);
    Http::fake(['bitrix.example.test/*' => Http::response(['result' => 1234])]);
    app(SendInquiryToBitrix::class)->handle(new StorefrontInquiryCreated($inquiry));

    Http::assertSent(static function (HttpRequest $request): bool {
        $fields = $request->data()['fields'] ?? [];
        return ($fields['UTM_SOURCE'] ?? null) === 'yandex'
            && ($fields['UTM_MEDIUM'] ?? null) === 'cpc'
            && ($fields['UTM_CAMPAIGN'] ?? null) === 'parts_2026'
            && str_contains($fields['COMMENTS'] ?? '', 'yclid: 1234567890123456789');
    });
});

test('untrusted campaign tags and duplicated query keys never enter the stored attribution', function (): void {
    $this->get('/about?utm_source=yandex&utm_source=google&utm_medium=cpc&utm_campaign=token_secret&utm_term=phone_123')->assertOk();
    $this->postJson(route('storefront.inquiries.store'), [
        'type' => StorefrontInquiryType::GeneralConsultation->value,
        'name' => 'Test Customer',
        'phone' => '+79990000000',
        'source_code' => 'about',
        'utm_source' => 'forged', // Form fields cannot override session attribution.
    ])->assertCreated();

    expect(StorefrontInquiry::query()->sole()->marketing_attribution)->toBe(['utm_medium' => 'cpc']);
});

test('ad click ID with a long numeric value is accepted but phone-like UTM values are rejected', function (): void {
    expect(MarketingAttribution::sanitize([
        'yclid' => '1234567890123456789',
        'utm_content' => '79991234567',
        'utm_source' => 'yandex',
        'utm_term' => 'some_email',
    ]))->toBe(['utm_source' => 'yandex', 'yclid' => '1234567890123456789']);
});

test('numeric Yandex Direct campaign and creative IDs survive attribution sanitization', function (): void {
    $safe = MarketingAttribution::sanitize([
        'utm_source' => 'yandex',
        'utm_medium' => 'cpc',
        'utm_campaign' => '123456789',
        'utm_content' => 'ad_987654321',
        'utm_term' => '234567890',
        'utm_id' => '87654321',
        'yclid' => '1234567890123456789',
    ]);

    expect($safe)->toMatchArray([
        'utm_campaign' => '123456789',
        'utm_content' => 'ad_987654321',
        'utm_term' => '234567890',
        'utm_id' => '87654321',
        'yclid' => '1234567890123456789',
    ])->and(MarketingAttribution::bitrixUtmFields($safe)['UTM_CAMPAIGN'])->toBe('123456789');

    $this->get('/about?utm_source=yandex&utm_medium=cpc&utm_campaign=123456789&utm_content=ad_987654321')->assertOk();
    $this->postJson(route('storefront.inquiries.store'), [
        'type' => StorefrontInquiryType::GeneralConsultation->value,
        'name' => 'Test Customer',
        'phone' => '+79990000000',
        'source_code' => 'about',
    ])->assertCreated();
    expect(StorefrontInquiry::query()->sole()->marketing_attribution['utm_campaign'])->toBe('123456789');
});

test('first ad landing becomes a snapshot on an order and standard Bitrix fields are sent', function (): void {
    $this->get('/about?utm_source=yandex&utm_medium=cpc&utm_campaign=bodywork&utm_content=campaign_a&yclid=1234567890123456789')->assertOk();

    DeliveryMethodSetting::factory()->create([
        'code' => DeliveryMethod::Pickup,
        'price_mode' => DeliveryPriceMode::Free,
        'base_price' => 0,
        'is_active' => true,
    ]);
    PaymentMethodSetting::factory()->create([
        'code' => PaymentMethod::Sbp,
        'is_active' => true,
    ]);
    $variant = ProductVariant::factory()->default()->create(['price' => 1500, 'stock_quantity' => null]);
    $cart = Cart::factory()->create();
    app(CartManager::class)->addItem(
        Request::create('/cart', 'GET', [], [CartManager::COOKIE_NAME => $cart->token]),
        $variant->id,
        1,
    );

    $this->withCookie(CartManager::COOKIE_NAME, $cart->token)
        ->post(route('checkout.store'), [
            'customer_name' => 'Test Customer',
            'customer_phone' => '+79990000000',
            'customer_city' => 'Москва',
            'delivery_method' => DeliveryMethod::Pickup->value,
            'payment_method' => PaymentMethod::Sbp->value,
            'agree_terms' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

    $order = Order::query()->sole();
    expect($order->marketing_attribution)->toMatchArray([
        'utm_source' => 'yandex',
        'utm_medium' => 'cpc',
        'utm_campaign' => 'bodywork',
        'utm_content' => 'campaign_a',
        'yclid' => '1234567890123456789',
    ]);

    config()->set([
        'shop.orders.bitrix_enabled' => true,
        'shop.bitrix.webhook_url' => 'https://bitrix.example.test/rest/1/test',
        'shop.bitrix.order_product_rows_enabled' => false,
    ]);
    Http::fake(['bitrix.example.test/*' => Http::response(['result' => 3456])]);
    app(SendOrderToBitrix::class)->handle(new OrderCreated($order));

    Http::assertSent(static function (HttpRequest $request): bool {
        $fields = $request->data()['fields'] ?? [];
        return ($fields['UTM_SOURCE'] ?? null) === 'yandex'
            && ($fields['UTM_MEDIUM'] ?? null) === 'cpc'
            && ($fields['UTM_CAMPAIGN'] ?? null) === 'bodywork'
            && ($fields['UTM_CONTENT'] ?? null) === 'campaign_a'
            && str_contains($fields['SOURCE_DESCRIPTION'] ?? '', 'yclid: 1234567890123456789');
    });
});
