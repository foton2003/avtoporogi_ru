<?php

use App\Enums\DeliveryMethod;
use App\Enums\DeliveryPriceMode;
use App\Enums\PaymentMethod;
use App\Enums\StorefrontInquiryType;
use App\Events\OrderCreated;
use App\Events\StorefrontInquiryCreated;
use App\Models\Cart;
use App\Models\DeliveryMethodSetting;
use App\Models\Order;
use App\Models\PaymentMethodSetting;
use App\Models\ProductVariant;
use App\Models\PromoCode;
use App\Services\Analytics\Metrika;
use App\Services\CartManager;
use App\Services\Storefront\StorefrontInquiryService;
use Database\Seeders\FaqSeeder;
use Database\Seeders\ShopSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('metrika.enabled', true);
    Event::fake([StorefrontInquiryCreated::class, OrderCreated::class]);
});

function metrikaPayload(): array
{
    return ['type' => StorefrontInquiryType::GeneralConsultation->value,
        'name' => 'Private Customer', 'phone' => '+79991234567', 'email' => 'private@example.test',
        'message' => 'Private message', 'source_code' => 'faq', 'company_website' => ''];
}

function metrikaPageEvents($response): array
{
    preg_match('/<script type="application\/json" data-metrika-events>(.*?)<\/script>/s', $response->getContent(), $matches);

    return json_decode($matches[1] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
}

test('public counter appears once, is optional, and is absent in admin', function () {
    $this->seed([ShopSettingsSeeder::class, FaqSeeder::class]);
    $page = $this->get(route('faq'))->assertOk();
    expect(substr_count($page->getContent(), 'https://mc.yandex.ru/metrika/tag.js'))->toBe(1);
    $page->assertSee('ym-hide-content ym-disable-submit', false)->assertSee('ym-disable-keys', false)->assertSee("ecommerce: 'dataLayer'", false)->assertSee('defer: true', false);
    $this->get('/admin/login')->assertOk()->assertDontSee('mc.yandex.ru/metrika', false);
    config()->set('metrika.enabled', false);
    $this->get(route('faq'))->assertOk()->assertDontSee('metrika-counter', false)->assertDontSee('data-metrika-events', false);
    expect(app(Metrika::class)->lead())->toBe([]);
});

test('only confirmed inquiries emit lead without customer data and redirects consume once', function () {
    $this->seed([ShopSettingsSeeder::class, FaqSeeder::class]);
    $response = $this->postJson(route('storefront.inquiries.store'), metrikaPayload())->assertCreated();
    expect($response->json('metrika.0.goal'))->toBe('lead');
    $json = json_encode($response->json('metrika'));
    foreach (['Private', '79991234567', 'private@example.test', 'message', 'phone', 'email'] as $private) {
        expect($json)->not->toContain($private);
    }
    $this->postJson(route('storefront.inquiries.store'), [...metrikaPayload(), 'phone' => ''])
        ->assertUnprocessable()->assertJsonMissingPath('metrika');
    $this->from(route('faq'))->post(route('storefront.inquiries.store'), metrikaPayload())->assertRedirect();
    expect(metrikaPageEvents($this->get(route('faq'))->assertOk())[0]['goal'])->toBe('lead');
    expect(metrikaPageEvents($this->get(route('faq'))->assertOk()))->toBe([]);
});

test('cart analytics uses server snapshots and quantity deltas only after success', function () {
    $variant = ProductVariant::factory()->default()->create(['price' => 1500, 'stock_quantity' => null]);
    $cart = Cart::factory()->create();
    $this->withCredentials()->withCookie(CartManager::COOKIE_NAME, $cart->token);
    $response = $this->postJson(route('cart.items.store'), ['product_variant_id' => $variant->id, 'quantity' => 2, 'price' => 1])->assertCreated();
    $response->assertJsonPath('metrika.0.ecommerce.add.products.0.price', 1500)
        ->assertJsonPath('metrika.0.ecommerce.add.products.0.id', 'variant:'.$variant->id)
        ->assertJsonPath('metrika.0.ecommerce.add.products.0.quantity', 2);
    $item = $cart->items()->sole();
    $this->patchJson(route('cart.items.update', $item), ['quantity' => 5])->assertOk()->assertJsonPath('metrika.0.ecommerce.add.products.0.quantity', 3);
    $this->patchJson(route('cart.items.update', $item), ['quantity' => 3])->assertOk()->assertJsonPath('metrika.0.ecommerce.remove.products.0.quantity', 2);
    $this->patchJson(route('cart.items.update', $item), ['quantity' => 3])->assertOk()->assertJsonPath('metrika', []);
    $this->patchJson(route('cart.items.update', $item), ['quantity' => 0])->assertUnprocessable()->assertJsonMissingPath('metrika');
    $this->deleteJson(route('cart.items.destroy', $item))->assertOk()->assertJsonPath('metrika.0.ecommerce.remove.products.0.quantity', 3);
});

test('cart clear emits removals and ordinary post uses one-time fallback', function () {
    $variant = ProductVariant::factory()->default()->create(['price' => 1500, 'stock_quantity' => null]);
    $cart = Cart::factory()->create();
    $this->withCookie(CartManager::COOKIE_NAME, $cart->token)->post(route('cart.items.store'), ['product_variant_id' => $variant->id, 'quantity' => 2])->assertRedirect();
    expect(metrikaPageEvents($this->get(route('cart.show'))->assertOk())[0]['ecommerce']['add']['products'][0]['quantity'])->toBe(2);
    expect(metrikaPageEvents($this->get(route('cart.show'))->assertOk()))->toBe([]);
    $this->withCredentials()->deleteJson(route('cart.clear'))->assertOk()->assertJsonPath('metrika.0.ecommerce.remove.products.0.quantity', 2);
});

test('detail uses the same real variant identity as the cart', function () {
    $variant = ProductVariant::factory()->default()->create(['price' => 1500, 'stock_quantity' => null]);
    $page = $this->get(route('products.show', $variant->product->slug))->assertOk();
    expect(metrikaPageEvents($page)[0]['ecommerce']['detail']['products'][0])->toMatchArray([
        'id' => 'variant:'.$variant->id, 'price' => 1500, 'quantity' => 1,
    ]);
});

test('purchase is authorized one-time and uses saved items and actual revenue without PII', function () {
    $delivery = DeliveryMethodSetting::factory()->create(['code' => DeliveryMethod::Pickup, 'base_price' => 490, 'price_mode' => DeliveryPriceMode::Fixed, 'is_active' => true]);
    $payment = PaymentMethodSetting::factory()->create(['code' => PaymentMethod::Sbp, 'is_active' => true]);
    $variant = ProductVariant::factory()->default()->create(['price' => 1500, 'stock_quantity' => null]);
    $promo = PromoCode::factory()->fixed(300)->create(['allow_sale_items' => true]);
    $cart = Cart::factory()->create(['promo_code_id' => $promo->id]);
    app(CartManager::class)->addItem(Request::create('/cart', 'GET', [], [CartManager::COOKIE_NAME => $cart->token]), $variant->id, 2);
    $response = $this->withCookie(CartManager::COOKIE_NAME, $cart->token)->post(route('checkout.store'), [
        'customer_name' => 'Private Customer', 'customer_phone' => '+79991234567', 'customer_email' => 'private@example.test',
        'customer_city' => 'Private City', 'customer_address' => 'Private Address', 'customer_comment' => 'Private Comment',
        'delivery_method' => $delivery->code->value, 'payment_method' => $payment->code->value, 'agree_terms' => '1',
    ])->assertRedirect();
    $order = Order::query()->sole();
    $this->get(route('checkout.success', ['order' => $order->number, 'token' => 'invalid']))->assertNotFound();
    $location = $response->headers->get('Location');
    $page = $this->get($location)->assertOk()->assertSee('thanks ym-hide-content', false);
    $events = metrikaPageEvents($page);
    expect($events[0]['ecommerce']['purchase']['actionField'])->toBe(['id' => $order->number, 'revenue' => 3190]);
    expect($events[0]['ecommerce']['purchase']['products'][0])->toMatchArray(['price' => 1500, 'quantity' => 2, 'id' => 'variant:'.$variant->id]);
    expect(json_encode($events))->not->toContain('Private')->not->toContain('79991234567')->not->toContain('private@example.test')->not->toContain('lead');
    expect(metrikaPageEvents($this->get($location)->assertOk()))->toBe([]);
    $order->load('items');
    expect(app(Metrika::class)->purchase($order)[0]['ecommerce']['purchase'])->toMatchArray([
        'actionField' => ['id' => $order->number, 'revenue' => 3190.0],
    ])->and(app(Metrika::class)->purchase($order)[0]['ecommerce']['purchase']['products'][0]['discount'])->toBe(150.0);
});

test('a failed inquiry persistence never emits a lead', function () {
    $service = Mockery::mock(StorefrontInquiryService::class);
    $service->shouldReceive('create')->once()->andThrow(new RuntimeException('Test persistence failure'));
    app()->instance(StorefrontInquiryService::class, $service);
    $this->postJson(route('storefront.inquiries.store'), metrikaPayload())
        ->assertStatus(500)->assertJsonMissingPath('metrika');
    expect(session('metrika_events'))->toBeNull();
});
