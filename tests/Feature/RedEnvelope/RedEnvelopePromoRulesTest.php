<?php

namespace Tests\Feature\RedEnvelope;

use App\Enums\PaymentStatus;
use App\Models\Client;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Order\OrderUpdateService;
use App\Services\PromoCode\PromoCodeValidationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Правила промокода-сертификата «Красного конверта» (этап В): минимальная сумма заказа (от 3 000 ₽) и «только
 * привязанным клиентам» во всех путях применения: корзина, оформление, заказ из админки.
 */
class RedEnvelopePromoRulesTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        // Оформление заказа не должно ходить в МойСклад и рассылать сообщения.
        Bus::fake([\App\Jobs\SyncOrderToMoySkladJob::class, \App\Services\Notifications\Jobs\SendNotificationJob::class]);
    }

    private function client(): Client
    {
        return Client::create(['email' => 'rules-'.uniqid().'@example.com', 'password' => bcrypt('secret')]);
    }

    private function product(float $price, string $name = 'Трусики'): Product
    {
        return Product::create([
            'name' => $name.' '.uniqid(), 'slug' => 'rules-product-'.uniqid(), 'price' => $price,
            'currency' => 'RUB', 'is_active' => true, 'has_variants' => false, 'stock_quantity' => 50,
        ]);
    }

    private function certificate(array $attributes = []): PromoCode
    {
        return PromoCode::create(array_merge([
            'code' => 'CERT'.strtoupper(uniqid()),
            'discount_amount' => 500,
            'discount_type' => 'fixed',
            'discount_behavior' => PromoCode::DISCOUNT_BEHAVIOR_STACK,
            'starts_at' => now()->subDay(),
            'expires_at' => now()->addDays(10),
            'min_order_amount' => 3000,
            'is_active' => true,
            'type' => 'all',
            'customer_type' => PromoCode::CUSTOMER_TYPE_AUTHORIZED,
            'applies_to_all_clients' => false,
            'applies_to_all_products' => true,
            'template_type' => PromoCode::TEMPLATE_RED_ENVELOPE,
        ], $attributes));
    }

    private function link(PromoCode $promo, Client $client): void
    {
        DB::table('promo_code_client')->insert([
            'promo_code_id' => $promo->id, 'client_id' => $client->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function cartUrl(PromoCode $promo, array $lines, array $extra = []): string
    {
        $products = [];
        $quantities = [];
        foreach ($lines as [$product, $qty]) {
            $products[$product->id] = '';
            $quantities[$product->id] = [0 => $qty];
        }

        return '/api/promo-codes/validate?'.http_build_query(array_merge([
            'code' => $promo->code, 'product_ids' => $products, 'quantities' => $quantities,
        ], $extra));
    }

    private function checkoutPayload(Product $product, int $quantity, PromoCode $promo): array
    {
        return [
            'delivery_address' => ['country' => 'Россия', 'city' => 'Москва', 'address' => 'Тестовая улица, 1'],
            'user' => ['first_name' => 'Тест', 'last_name' => 'Покупатель', 'phone' => '+79990000000', 'email' => 'rules-buyer@example.com'],
            'recipient' => ['first_name' => 'Тест', 'last_name' => 'Покупатель', 'phone' => '+79990000000'],
            'items' => [['product_id' => $product->id, 'quantity' => $quantity, 'price' => (float) $product->price]],
            'promo_code' => $promo->code,
        ];
    }

    // ── минимальная сумма

    public function test_the_cart_rejects_the_certificate_below_the_minimum_and_accepts_it_at_the_minimum(): void
    {
        $client = $this->client();
        $promo = $this->certificate();
        $this->link($promo, $client);
        $product = $this->product(1500);
        Sanctum::actingAs($client);

        $this->getJson($this->cartUrl($promo, [[$product, 1]]))
            ->assertStatus(400)
            ->assertJsonPath('code', 'MIN_ORDER_AMOUNT_NOT_MET')
            ->assertJsonPath('message', 'Промокод действует на заказ от 3 000 ₽: добавьте товаров ещё на 1 500 ₽')
            ->assertJsonPath('difference', 1500);

        $this->getJson($this->cartUrl($promo, [[$product, 2]]))->assertOk()->assertJsonPath('success', true);
    }

    public function test_the_minimum_counts_the_whole_cart_and_ignores_gift_card_products(): void
    {
        $client = $this->client();
        $promo = $this->certificate();
        $this->link($promo, $client);
        $pants = $this->product(2000);
        $giftCard = $this->product(2000, PromoCode::GIFT_CARD_PRODUCT_NAME);
        Sanctum::actingAs($client);

        // 2000 + 2000 подарочной карты: подарочная карта в сумму не входит.
        $giftCard->update(['name' => PromoCode::GIFT_CARD_PRODUCT_NAME]);
        $this->getJson($this->cartUrl($promo, [[$pants, 1], [$giftCard, 1]]))
            ->assertStatus(400)->assertJsonPath('code', 'MIN_ORDER_AMOUNT_NOT_MET')->assertJsonPath('difference', 1000);

        $this->getJson($this->cartUrl($promo, [[$pants, 1], [$this->product(1000), 1]]))->assertOk();
    }

    public function test_a_code_without_a_minimum_is_not_affected(): void
    {
        $client = $this->client();
        $promo = $this->certificate(['min_order_amount' => null, 'template_type' => 'regular', 'applies_to_all_clients' => true]);
        Sanctum::actingAs($client);

        $this->getJson($this->cartUrl($promo, [[$this->product(100), 1]]))->assertOk();
    }

    public function test_checkout_rejects_the_certificate_below_the_minimum_and_creates_no_order(): void
    {
        $client = $this->client();
        $promo = $this->certificate();
        $this->link($promo, $client);
        $product = $this->product(1500);
        Sanctum::actingAs($client);
        $orders = Order::count();

        $this->postJson('/api/public/orders', $this->checkoutPayload($product, 1, $promo))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'MIN_ORDER_AMOUNT_NOT_MET')
            ->assertJsonPath('details.difference', 1500);

        $this->assertSame($orders, Order::count());
        $this->assertSame(0, $promo->usages()->count());
    }

    public function test_checkout_accepts_the_certificate_at_the_minimum_and_records_the_usage(): void
    {
        $client = $this->client();
        $promo = $this->certificate();
        $this->link($promo, $client);
        $product = $this->product(1500);
        Sanctum::actingAs($client);

        $this->postJson('/api/public/orders', $this->checkoutPayload($product, 2, $promo))
            ->assertCreated()->assertJsonPath('success', true);

        $this->assertSame(1, $promo->usages()->where('client_id', $client->id)->count());
    }

    public function test_the_minimum_uses_the_selling_price_not_the_old_price(): void
    {
        $client = $this->client();
        $promo = $this->certificate(['min_order_amount' => 3000]);
        $this->link($promo, $client);
        // Цена по прайсу 3 400, но на сайте продаётся за 2 900: «товаров на 3 000 ₽» в заказе нет.
        $product = $this->product(2900);
        $product->update(['old_price' => 3400]);
        Sanctum::actingAs($client);

        $this->postJson('/api/public/orders', $this->checkoutPayload($product, 1, $promo))
            ->assertUnprocessable()->assertJsonPath('code', 'MIN_ORDER_AMOUNT_NOT_MET')->assertJsonPath('details.difference', 100);
    }

    // ── только привязанным клиентам

    public function test_an_unlinked_client_cannot_use_the_certificate_even_when_nobody_is_linked(): void
    {
        $promo = $this->certificate(['min_order_amount' => null]);
        $stranger = $this->client();
        $service = app(PromoCodeValidationService::class);

        $result = $service->validate($promo->code, $stranger);
        $this->assertFalse($result['success']);
        $this->assertSame('PROMO_NOT_FOR_CLIENT', $result['code']);

        $guest = $service->validate($promo->code, null);
        $this->assertFalse($guest['success']);
        $this->assertSame('PROMO_REQUIRES_AUTH', $guest['code']);
    }

    public function test_the_linked_client_can_use_it_and_a_manager_only_for_a_linked_client(): void
    {
        $promo = $this->certificate(['min_order_amount' => null]);
        $owner = $this->client();
        $stranger = $this->client();
        $this->link($promo, $owner);
        $service = app(PromoCodeValidationService::class);

        $this->assertTrue($service->validate($promo->code, $owner)['success']);
        $this->assertTrue($service->validate($promo->code, $owner, true)['success']);

        $refused = $service->validate($promo->code, $stranger, true);
        $this->assertFalse($refused['success'], 'менеджер не выдаёт чужой сертификат, пока клиента не привяжут к коду');
        $this->assertSame('PROMO_NOT_FOR_CLIENT', $refused['code']);

        $this->link($promo, $stranger);
        $this->assertTrue($service->validate($promo->code, $stranger, true)['success']);
    }

    public function test_the_guard_holds_even_if_someone_ticks_apply_to_all_clients(): void
    {
        $promo = $this->certificate(['min_order_amount' => null, 'applies_to_all_clients' => true]);
        $stranger = $this->client();

        $this->assertFalse(app(PromoCodeValidationService::class)->validate($promo->code, $stranger)['success']);
        $this->assertFalse($promo->isAvailableForClient($stranger->id));
    }

    public function test_the_cart_applies_the_same_guard(): void
    {
        $promo = $this->certificate(['min_order_amount' => null]);
        $owner = $this->client();
        $stranger = $this->client();
        $this->link($promo, $owner);
        $product = $this->product(500);

        Sanctum::actingAs($stranger);
        $this->getJson($this->cartUrl($promo, [[$product, 1]]))->assertStatus(400);

        $this->app['auth']->forgetGuards();
        $this->getJson($this->cartUrl($promo, [[$product, 1]]))->assertStatus(400);

        Sanctum::actingAs($owner);
        $this->getJson($this->cartUrl($promo, [[$product, 1]]))->assertOk();

        // Предпросмотр менеджера: тот же отказ для клиента без привязки, и успех для привязанного.
        Sanctum::actingAs(User::factory()->create());
        $this->getJson($this->cartUrl($promo, [[$product, 1]], ['client_id' => $stranger->id]))->assertStatus(400);
        $this->getJson($this->cartUrl($promo, [[$product, 1]], ['client_id' => $owner->id]))->assertOk();
    }

    public function test_checkout_applies_the_same_guard(): void
    {
        $promo = $this->certificate(['min_order_amount' => null]);
        $stranger = $this->client();
        $product = $this->product(500);
        Sanctum::actingAs($stranger);

        $this->postJson('/api/public/orders', $this->checkoutPayload($product, 1, $promo))
            ->assertUnprocessable()->assertJsonPath('details.code', 'PROMO_NOT_FOR_CLIENT');
    }

    // ── форма промокода в админке

    public function test_editing_a_certificate_in_the_admin_form_keeps_its_template_and_minimum(): void
    {
        $promo = $this->certificate();
        Sanctum::actingAs(User::factory()->create());

        // Форма админки всегда присылает template_type = regular (она знает только birthday и regular).
        $this->putJson('/api/promo-codes/'.$promo->id, [
            'code' => $promo->code, 'description' => 'Новое описание', 'discount_amount' => 500, 'discount_type' => 'fixed',
            'discount_behavior' => 'stack', 'starts_at' => '2026-12-01', 'expires_at' => '2027-01-31', 'is_active' => true,
            'customer_type' => 'authorized', 'template_type' => 'regular', 'type' => 'all', 'min_order_amount' => 3000,
        ])->assertOk();

        $fresh = $promo->fresh();
        $this->assertSame(PromoCode::TEMPLATE_RED_ENVELOPE, $fresh->template_type);
        $this->assertSame('Новое описание', $fresh->description);
        $this->assertSame(3000.0, (float) $fresh->min_order_amount);
    }

    public function test_the_admin_form_can_set_and_clear_the_minimum_of_a_regular_code(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $payload = [
            'code' => 'MIN'.strtoupper(uniqid()), 'discount_amount' => 100, 'discount_type' => 'fixed', 'discount_behavior' => 'stack',
            'starts_at' => '2026-12-01', 'expires_at' => '2027-01-31', 'is_active' => true, 'customer_type' => 'all',
            'type' => 'all', 'applies_to_all_clients' => true, 'min_order_amount' => 2500,
        ];

        $id = $this->postJson('/api/promo-codes', $payload)->assertCreated()->json('data.id');
        $this->assertSame(2500.0, (float) PromoCode::find($id)->min_order_amount);

        $this->putJson('/api/promo-codes/'.$id, array_merge($payload, ['min_order_amount' => null]))->assertOk();
        $this->assertNull(PromoCode::find($id)->min_order_amount);
    }

    // ── правка заказа менеджером

    private function orderWithItem(Client $client, float $price, int $quantity = 1): Order
    {
        $order = Order::factory()->create([
            'client_id' => $client->id, 'status' => 'new', 'payment_status' => PaymentStatus::PENDING,
            'total_amount' => $price * $quantity, 'delivery_cost' => 0,
        ]);
        OrderItem::create([
            'order_id' => $order->id, 'product_id' => $this->product($price)->id, 'quantity' => $quantity,
            'price' => $price, 'discount' => 0,
        ]);

        return $order->fresh();
    }

    private function applyCodeToOrder(Order $order, string $code): void
    {
        $method = new \ReflectionMethod(OrderUpdateService::class, 'applyPromoCodeChange');
        $method->setAccessible(true);
        $method->invoke(app(OrderUpdateService::class), $order, $code);
    }

    public function test_a_manager_cannot_attach_the_certificate_to_an_order_below_the_minimum(): void
    {
        $client = $this->client();
        $promo = $this->certificate();
        $this->link($promo, $client);
        $order = $this->orderWithItem($client, 1500);

        $this->applyCodeToOrder($order, $promo->code);

        $this->assertNull($order->fresh()->promo_code_id);
        $this->assertSame(0, $promo->usages()->where('order_id', $order->id)->count());
        $this->assertDatabaseHas('order_histories', ['order_id' => $order->id]);
        $this->assertTrue(
            DB::table('order_histories')->where('order_id', $order->id)->where('description', 'like', '%не применён%')->exists()
        );
    }

    public function test_a_manager_can_attach_the_certificate_when_the_minimum_is_reached(): void
    {
        $client = $this->client();
        $promo = $this->certificate();
        $this->link($promo, $client);
        $order = $this->orderWithItem($client, 3000);

        $this->applyCodeToOrder($order, $promo->code);

        $this->assertSame($promo->id, $order->fresh()->promo_code_id);
        $this->assertSame(1, $promo->usages()->where('order_id', $order->id)->count());
    }
}
