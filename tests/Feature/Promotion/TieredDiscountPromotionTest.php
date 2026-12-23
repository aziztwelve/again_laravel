<?php

namespace Tests\Feature\Promotion;

use App\Models\Client;
use App\Models\Discount;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PromoCode;
use App\Models\Promotion;
use App\Models\PromotionUsage;
use App\Models\User;
use App\Services\Order\OrderCreationService;
use App\Services\Order\OrderDiscountService;
use App\Services\Order\OrderUpdateService;
use App\Services\Order\OrderValidationService;
use App\Services\Promotion\TieredDiscountService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TieredDiscountPromotionTest extends TestCase
{
    use DatabaseTransactions;

    private const TIERS = [[3, 10], [5, 15], [7, 20]];

    private function product(float $price = 1000, array $attributes = []): Product
    {
        return Product::create(array_merge([
            'name' => 'Товар '.uniqid(), 'price' => $price, 'is_active' => true, 'stock_quantity' => 100,
        ], $attributes));
    }

    /** @param  Product[]  $products */
    private function promotion(array $products, array $attributes = [], array $tiers = self::TIERS): Promotion
    {
        $promotion = Promotion::create(array_merge([
            'type' => Promotion::TYPE_TIERED_DISCOUNT, 'name' => 'Ступени '.uniqid(), 'min_purchase_amount' => 0,
            'allow_promo_codes' => true, 'is_active' => true, 'priority' => 10,
        ], $attributes));
        $promotion->triggerProducts()->sync(array_map(fn (Product $p) => $p->id, $products));
        foreach ($tiers as [$quantity, $percent]) {
            $promotion->tiers()->create(['min_quantity' => $quantity, 'discount_percent' => $percent]);
        }

        return $promotion;
    }

    private function line(Product $product, int $quantity, float $price = 1000, ?int $variantId = null): array
    {
        return ['product_id' => $product->id, 'product_variant_id' => $variantId, 'quantity' => $quantity, 'price' => $price];
    }

    private function promoCode(array $attributes = []): PromoCode
    {
        return PromoCode::create(array_merge([
            'code' => 'T'.strtoupper(uniqid()), 'discount_type' => 'percentage', 'discount_amount' => 10,
            'discount_behavior' => 'stack', 'is_active' => true, 'type' => 'all', 'applies_to_all_products' => true,
            'applies_to_all_clients' => true, 'customer_type' => 'all',
        ], $attributes));
    }

    private function checkout(array $items, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/public/orders', array_merge([
            'delivery_address' => ['country' => 'Россия', 'city' => 'Москва', 'address' => 'Тестовая улица, 1'],
            'user' => ['first_name' => 'Тест', 'last_name' => 'Покупатель', 'phone' => '+79990000000', 'email' => 'tier-guest@example.com'],
            'recipient' => ['first_name' => 'Тест', 'last_name' => 'Покупатель', 'phone' => '+79990000000'],
            'items' => $items,
        ], $extra));
    }

    private function lastOrder(): Order
    {
        return Order::query()->latest('id')->firstOrFail();
    }

    /** Цены корзины, которые видит покупатель. */
    private function cart(array $items, bool $hasPromoCode = false): array
    {
        return $this->postJson('/api/public/cart/refresh-prices', ['items' => $items, 'has_promo_code' => $hasPromoCode])
            ->assertOk()->json();
    }

    public function test_highest_reached_tier_applies_to_all_participating_units(): void
    {
        $product = $this->product();
        $this->promotion([$product]);

        foreach ([1 => 1000, 2 => 1000, 3 => 900, 4 => 900, 5 => 850, 6 => 850, 7 => 800, 12 => 800] as $quantity => $price) {
            $this->assertEquals($price, $this->cart([$this->line($product, $quantity)])['items'][0]['price'], "{$quantity} шт.");
        }
    }

    public function test_unavailable_products_do_not_count_towards_the_tier(): void
    {
        $product = $this->product();
        $gone = $this->product(500, ['is_active' => false]);
        $this->promotion([$product, $gone]);

        $cart = $this->cart([$this->line($product, 2), $this->line($gone, 1)]);

        $this->assertEquals(1000, $cart['items'][0]['price']);
        $this->assertFalse($cart['items'][1]['available']);
        $this->assertSame(2, $cart['tiered_promotions'][0]['quantity']);
    }

    public function test_units_of_different_participating_products_are_counted_together(): void
    {
        [$a, $b, $other] = [$this->product(1000), $this->product(500), $this->product(700)];
        $this->promotion([$a, $b]);

        $cart = $this->cart([$this->line($a, 1), $this->line($b, 2, 500), $this->line($other, 5, 700)]);

        $this->assertEquals([900, 450, 700], array_column($cart['items'], 'price'));
        $this->assertEquals([1000, 500], array_slice(array_column($cart['items'], 'old_price'), 0, 2));
        $state = $cart['tiered_promotions'][0];
        $this->assertSame(3, $state['quantity']);
        $this->assertEquals(10, $state['current']['discount_percent']);
        $this->assertSame(2, $state['next']['missing']);
        $this->assertEquals(15, $state['next']['discount_percent']);
    }

    public function test_only_selected_variants_participate(): void
    {
        $product = $this->product(1000, ['has_variants' => true]);
        $variant = fn (string $name) => ProductVariant::create([
            'product_id' => $product->id, 'name' => $name, 'sku' => 't-'.uniqid(), 'price' => 1000, 'stock_quantity' => 50, 'is_active' => true,
        ]);
        [$small, $big] = [$variant('S'), $variant('L')];
        $this->promotion([$product])->triggerProducts()->sync([$product->id => ['variant_ids' => [$small->id]]]);

        $cart = $this->cart([$this->line($product, 2, 1000, $small->id), $this->line($product, 5, 1000, $big->id)]);
        $this->assertEquals([1000, 1000], array_column($cart['items'], 'price'));

        $cart = $this->cart([$this->line($product, 3, 1000, $small->id), $this->line($product, 5, 1000, $big->id)]);
        $this->assertEquals([900, 1000], array_column($cart['items'], 'price'));
    }

    public function test_dates_activity_limit_and_segment_are_respected(): void
    {
        $segment = \App\Models\Segments\Segment::create(['name' => 'Seg '.uniqid(), 'is_active' => true]);
        foreach ([
            ['is_active' => false],
            ['starts_at' => now()->addDay()],
            ['ends_at' => now()->subDays(2)],
            ['max_uses' => 1, 'times_used' => 1],
        ] as $attributes) {
            $product = $this->product();
            $this->promotion([$product], $attributes);
            $this->assertEquals(1000, $this->cart([$this->line($product, 5)])['items'][0]['price'], json_encode($attributes));
        }

        $product = $this->product();
        $this->promotion([$product])->segments()->attach($segment->id);
        $this->assertEquals(1000, $this->cart([$this->line($product, 5)])['items'][0]['price']);
    }

    public function test_overlapping_promotions_give_the_largest_percent_not_the_sum(): void
    {
        $product = $this->product();
        $this->promotion([$product], ['priority' => 100], [[2, 5]]);
        $best = $this->promotion([$product], ['priority' => 1], [[3, 30]]);

        $lines = app(TieredDiscountService::class)->evaluate([$this->line($product, 3)])['lines'];

        $this->assertSame(['promotion_id' => $best->id, 'percent' => 30.0], $lines[0]);
    }

    public function test_checkout_stores_discounted_price_usage_and_snapshot(): void
    {
        $product = $this->product();
        $promotion = $this->promotion([$product]);

        $this->checkout([$this->line($product, 5, 850)])->assertCreated();

        $order = $this->lastOrder();
        $item = $order->items()->firstOrFail();
        $this->assertEquals(850, $item->price);
        $this->assertEquals(150, $item->discount, 'Скидка в позиции хранится за штуку');
        $this->assertSame($promotion->id, (int) $item->tier_promotion_id);
        $this->assertEquals(15, $item->tier_discount_percent);
        $this->assertEquals(4250, $order->total_amount);
        $this->assertEquals(750, $order->total_items_discount);
        $this->assertSame(1, PromotionUsage::where('order_id', $order->id)->where('promotion_id', $promotion->id)->count());
        $this->assertSame(1, $promotion->fresh()->times_used);
    }

    public function test_checkout_rejects_a_price_from_an_ended_promotion(): void
    {
        $product = $this->product();
        $this->promotion([$product], ['ends_at' => now()->subDays(2)]);

        $this->checkout([$this->line($product, 5, 850)])->assertStatus(422);
    }

    public function test_promo_code_stacks_when_the_promotion_allows_it(): void
    {
        $product = $this->product();
        $this->promotion([$product]);
        $promo = $this->promoCode();

        $preview = $this->getJson('/api/promo-codes/validate?'.http_build_query([
            'code' => $promo->code, 'product_ids' => [$product->id => ''], 'quantities' => [$product->id => [0 => 3]],
        ]))->assertOk()->json('applicable_products.0');
        $this->assertEquals(900, $preview['price_after_discount']);
        $this->assertEquals(810, $preview['final_price']);
        $this->assertEquals(100, $preview['tier_discount']);

        $this->checkout([$this->line($product, 3, 810)], ['promo_code' => $promo->code])->assertCreated();
        $order = $this->lastOrder();
        $this->assertEquals(2430, $order->total_amount);
        $this->assertEquals(300, $order->total_items_discount);
        $this->assertEquals(270, $order->total_promo_discount);
    }

    public function test_promo_code_replaces_tiers_when_the_promotion_forbids_it(): void
    {
        $product = $this->product();
        $promotion = $this->promotion([$product], ['allow_promo_codes' => false]);
        $promo = $this->promoCode(['discount_type' => 'fixed', 'discount_amount' => 300]);

        $cart = $this->cart([$this->line($product, 3)], true);
        $this->assertEquals(1000, $cart['items'][0]['price']);
        $this->assertTrue($cart['tiered_promotions'][0]['blocked_by_promo_code']);

        $this->checkout([$this->line($product, 3, 900)], ['promo_code' => $promo->code])->assertCreated();
        $order = $this->lastOrder();
        $this->assertEquals(2700, $order->total_amount);
        $this->assertEquals(0, $order->total_items_discount);
        $this->assertSame(0, $promotion->fresh()->times_used);
    }

    public function test_fixed_promo_code_preview_matches_the_order(): void
    {
        [$a, $b] = [$this->product(1000), $this->product(333)];
        $this->promotion([$a]);
        $promo = $this->promoCode(['discount_type' => 'fixed', 'discount_amount' => 500]);

        $rows = $this->getJson('/api/promo-codes/validate?'.http_build_query([
            'code' => $promo->code, 'product_ids' => [$a->id => '', $b->id => ''],
            'quantities' => [$a->id => [0 => 3], $b->id => [0 => 1]],
        ]))->assertOk()->json('applicable_products');
        $preview = $rows[0]['final_price'] * 3 + $rows[1]['final_price'];

        $this->checkout([
            $this->line($a, 3, $rows[0]['final_price']), $this->line($b, 1, $rows[1]['final_price']),
        ], ['promo_code' => $promo->code])->assertCreated();

        $this->assertEqualsWithDelta($preview, (float) $this->lastOrder()->total_amount, 0.001);
        $this->assertEqualsWithDelta(2533, $preview, 0.02);
    }

    private function orderWithTier(Product $product, int $quantity = 3): Order
    {
        $client = Client::factory()->create();
        $service = app(OrderCreationService::class);
        $items = app(OrderValidationService::class)->validateOrderItems([$this->line($product, $quantity)], null, null, $client)['validated_items'];
        $order = $service->createOrder(['client_id' => $client->id, 'items' => [$this->line($product, $quantity)]], $client->id);
        $service->updateOrderTotals($order, $service->createOrderItems($order, $items));
        app(TieredDiscountService::class)->recordForOrder($order, $items);

        return $order->fresh();
    }

    public function test_manual_discount_keeps_the_tier_even_after_the_promotion_ended(): void
    {
        $product = $this->product();
        $promotion = $this->promotion([$product]);
        $order = $this->orderWithTier($product);
        $promotion->update(['is_active' => false]);
        $discount = Discount::create(['name' => 'Ручная '.uniqid(), 'type' => 'percentage', 'value' => 50, 'discount_type' => 'all', 'is_active' => false]);
        $order->appliedDiscounts()->attach($discount->id, ['applied_amount' => 0, 'position' => 0]);

        app(OrderDiscountService::class)->recalculate($order->fresh());

        $this->assertEquals(450, $order->items()->first()->price);
        $this->assertEquals(1350, $order->fresh()->total_amount);

        $order->appliedDiscounts()->detach();
        app(OrderDiscountService::class)->recalculate($order->fresh());
        $this->assertEquals(900, $order->items()->first()->price);
    }

    public function test_manager_promo_code_on_an_order_respects_the_promotion_flag(): void
    {
        foreach ([[true, 810, 300, 270], [false, 900, 0, 300]] as [$allow, $price, $itemsDiscount, $promoDiscount]) {
            $product = $this->product();
            $this->promotion([$product], ['allow_promo_codes' => $allow]);
            $order = $this->orderWithTier($product);
            $order->promo_code_id = $this->promoCode()->id;
            $order->save();

            $service = app(OrderDiscountService::class);
            $service->recalculate($order->fresh());
            $this->assertEquals($price, $order->items()->first()->price);
            $this->assertEquals($itemsDiscount, $order->fresh()->total_items_discount);
            $this->assertEquals($promoDiscount, $order->fresh()->total_promo_discount);

            // Пересборка сводки по строкам делит скидку так же, как полный пересчёт.
            $service->rebuildSummary($order->fresh());
            $this->assertEquals($itemsDiscount, $order->fresh()->total_items_discount);
            $this->assertEquals($promoDiscount, $order->fresh()->total_promo_discount);
        }
    }

    public function test_editing_the_order_does_not_change_existing_prices(): void
    {
        $product = $this->product();
        $other = $this->product(500);
        $this->promotion([$product]);
        $order = $this->orderWithTier($product);
        $item = $order->items()->first();

        app(OrderUpdateService::class)->update($order, ['items' => [
            ['id' => $item->id, 'product_id' => $product->id, 'quantity' => 2, 'price' => 900],
            ['product_id' => $other->id, 'quantity' => 1, 'price' => 500],
        ]]);

        $item->refresh();
        $this->assertEquals(900, $item->price);
        $this->assertEquals(10, $item->tier_discount_percent);
        $this->assertEquals(2300, $order->fresh()->total_amount);
        $this->assertEquals(200, $order->fresh()->total_items_discount);

        $summary = app(OrderDiscountService::class)->getTierDiscountsSummary($order->fresh())[0];
        $this->assertEquals([10, 2, 200], [$summary['percent'], $summary['quantity'], $summary['applied_amount']]);
    }

    public function test_cancelling_the_order_returns_the_usage(): void
    {
        $product = $this->product();
        $promotion = $this->promotion([$product]);
        $order = $this->orderWithTier($product);
        $gift = $order->items()->create(['product_id' => $product->id, 'quantity' => 1, 'price' => 0, 'discount' => 0, 'is_gift' => true]);

        app(OrderCreationService::class)->cancelOrder($order, 'тест');

        $this->assertSame(0, $promotion->fresh()->times_used);
        $this->assertSame(0, PromotionUsage::where('order_id', $order->id)->count());
        $this->assertNotNull($gift->fresh(), 'Подарок от магазина не удаляется вместе с акцией');
    }

    public function test_gift_promotion_still_works_next_to_a_tiered_one(): void
    {
        $product = $this->product();
        $giftProduct = $this->product(300);
        $this->promotion([$product], ['priority' => 100000, 'is_stackable' => true]);
        $gift = Promotion::create(['name' => 'Подарок '.uniqid(), 'min_purchase_amount' => 0, 'allow_promo_codes' => false, 'is_active' => true, 'priority' => 99999]);
        $gift->triggerProducts()->attach($product->id);
        $gift->giftProducts()->attach($giftProduct->id, ['quantity' => 1]);

        $response = $this->postJson('/api/public/promotions/check-applicable', [
            'items' => [$this->line($product, 3)], 'total' => 2700,
        ])->assertOk();
        $this->assertSame([$gift->id], array_column($response->json('data'), 'id'));
        $this->assertEquals(300, $response->json('tiered.discount_total'));

        $this->checkout([$this->line($product, 3, 900)], [
            'promotions' => [['promotion_id' => $gift->id, 'gift_product_id' => $giftProduct->id]],
        ])->assertCreated();
        $order = $this->lastOrder();
        $this->assertEquals(2700, $order->total_amount);
        $this->assertSame(1, $order->items()->where('is_gift', true)->count());
        $this->assertSame(2, PromotionUsage::where('order_id', $order->id)->count());
    }

    public function test_admin_creates_updates_and_copies_tiers(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product();
        $payload = [
            'type' => 'tiered_discount', 'name' => 'Конструктор '.uniqid(), 'min_purchase_amount' => null, 'allow_promo_codes' => false,
            'trigger_product_ids' => [$product->id], 'gift_products' => [],
            'tiers' => [['min_quantity' => 5, 'discount_percent' => 15], ['min_quantity' => 3, 'discount_percent' => 10]],
        ];

        $id = $this->postJson('/api/promotions', $payload)->assertCreated()
            ->assertJsonPath('data.type', 'tiered_discount')
            ->assertJsonPath('data.tiers.0.min_quantity', 3)
            ->assertJsonPath('data.tiers.1.discount_percent', 15)
            ->json('data.id');

        $payload['tiers'] = [['min_quantity' => 2, 'discount_percent' => 7.5]];
        $this->putJson("/api/promotions/{$id}", $payload)->assertOk()
            ->assertJsonCount(1, 'data.tiers')->assertJsonPath('data.tiers.0.discount_percent', 7.5);
        $this->postJson("/api/promotions/{$id}/duplicate")->assertCreated()
            ->assertJsonPath('data.type', 'tiered_discount')->assertJsonPath('data.tiers.0.min_quantity', 2);

        // Включение и выключение из списка ступени не трогает.
        $this->putJson("/api/promotions/{$id}", ['is_active' => false])->assertOk()->assertJsonCount(1, 'data.tiers');
    }

    public function test_admin_creates_one_day_promotion_and_finds_it_by_name(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $today = now()->format('Y-m-d');
        $name = 'Один день '.uniqid();
        $payload = [
            'type' => 'tiered_discount', 'name' => $name, 'allow_promo_codes' => false, 'is_active' => true,
            'starts_at' => "{$today}T00:00:00.000Z", 'ends_at' => "{$today}T00:00:00.000Z",
            'trigger_product_ids' => [$this->product()->id],
            'tiers' => [['min_quantity' => 3, 'discount_percent' => 10]],
        ];

        $id = $this->postJson('/api/promotions', $payload)->assertCreated()->json('data.id');
        $promotion = Promotion::findOrFail($id);
        $this->assertSame("{$today} 00:00:00", $promotion->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame("{$today} 23:59:59", $promotion->ends_at->format('Y-m-d H:i:s'));
        $this->assertTrue(Promotion::currentlyRunning()->whereKey($id)->exists());

        $this->postJson('/api/promotions', ['ends_at' => now()->subDay()->format('Y-m-d').'T00:00:00.000Z'] + $payload)
            ->assertStatus(422)->assertJsonValidationErrors('ends_at');

        $this->getJson('/api/promotions?search='.urlencode($name))->assertOk()
            ->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.id', $id);
    }

    public function test_admin_list_returns_only_product_fields_the_form_needs(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $trigger = $this->product(1500, ['description' => 'Длинное описание', 'has_variants' => true]);
        $variant = ProductVariant::create([
            'product_id' => $trigger->id, 'name' => 'M', 'sku' => 't-'.uniqid(), 'price' => 1500, 'stock_quantity' => 5, 'is_active' => true,
        ]);
        $gift = $this->product(500, ['description' => 'Описание подарка']);
        $promotion = $this->promotion([$trigger]);
        $promotion->triggerProducts()->sync([$trigger->id => ['variant_ids' => [$variant->id]]]);
        $promotion->giftProducts()->sync([$gift->id => ['quantity' => 2]]);

        $row = $this->getJson('/api/promotions?search='.urlencode($promotion->name))->assertOk()->json('data.data.0');

        $this->assertSame($trigger->id, $row['trigger_products'][0]['id']);
        $this->assertSame($trigger->name, $row['trigger_products'][0]['name']);
        $this->assertEquals(1500, $row['trigger_products'][0]['price']);
        $this->assertTrue($row['trigger_products'][0]['has_variants']);
        $this->assertSame([$variant->id], $row['trigger_products'][0]['pivot']['variant_ids']);
        $this->assertSame('M', $row['trigger_products'][0]['selected_variants'][0]['name']);
        $this->assertSame($gift->name, $row['gift_products'][0]['name']);
        $this->assertSame(2, (int) $row['gift_products'][0]['pivot']['quantity']);
        $this->assertArrayNotHasKey('description', $row['trigger_products'][0]);
        $this->assertArrayNotHasKey('description', $row['gift_products'][0]);
    }

    public function test_admin_rejects_wrong_tiers(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product();
        $save = fn (array $tiers) => $this->postJson('/api/promotions', [
            'type' => 'tiered_discount', 'name' => 'Ошибка', 'allow_promo_codes' => false,
            'trigger_product_ids' => [$product->id], 'tiers' => $tiers,
        ]);
        $tier = fn ($quantity, $percent) => ['min_quantity' => $quantity, 'discount_percent' => $percent];

        $save([])->assertStatus(422)->assertJsonValidationErrors('tiers');
        $save([$tier(3, 10), $tier(3, 15)])->assertStatus(422);
        $save([$tier(3, 10), $tier(5, 10)])->assertStatus(422)->assertJsonValidationErrors('tiers');
        $save([$tier(3, 100)])->assertStatus(422);
        $save([$tier(null, 10)])->assertStatus(422);
    }
}
