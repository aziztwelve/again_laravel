<?php

namespace Tests\Feature\Order;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Discount;
use App\Models\FreeShippingRule;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Order\OrderPaymentBalance;
use App\Services\Order\OrderUpdateService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Сценарии правки заказа из docs/tasks/order-edit-scenarios.md (часть без движения денег):
 * промокод и скидки на новых позициях, удаление позиции, подарок, запрет правки с «Отгружен», баланс оплаты.
 */
class OrderEditScenariosTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        FreeShippingRule::query()->update(['is_active' => false]);
    }

    private function product(float $price, ?float $fixedDiscount = null): Product
    {
        $product = Product::create([
            'name' => 'Edit test '.uniqid(), 'slug' => 'edit-test-'.uniqid(), 'price' => $price,
            'currency' => 'RUB', 'is_active' => true, 'has_variants' => false, 'stock_quantity' => 100,
        ]);
        if ($fixedDiscount !== null) {
            $discount = Discount::create([
                'name' => 'AD '.uniqid(), 'type' => 'fixed', 'value' => $fixedDiscount, 'is_active' => true,
                'customer_type' => Discount::CUSTOMER_TYPE_ALL, 'discount_type' => 'specific',
            ]);
            $product->discounts()->attach($discount->id);
        }

        return $product;
    }

    private function order(array $attrs = []): Order
    {
        return Order::create($attrs + [
            'order_number' => 'ES-'.uniqid(), 'status' => 'new', 'payment_status' => 'pending',
            'total_amount' => 0, 'delivery_cost' => 0, 'created_at' => now(),
        ]);
    }

    private function promo(string $type = 'percentage', float $amount = 10, string $behavior = PromoCode::DISCOUNT_BEHAVIOR_STACK): PromoCode
    {
        return PromoCode::create([
            'code' => 'ES'.strtoupper(uniqid()),
            'discount_amount' => $amount,
            'discount_type' => $type,
            'starts_at' => now()->subDay(),
            'expires_at' => now()->addDay(),
            'is_active' => true,
            'applies_to_all_clients' => true,
            'applies_to_all_products' => true,
            'discount_behavior' => $behavior,
        ]);
    }

    /** Сохранение позиций так, как его шлёт админка: все строки с id и ценой. */
    private function save(Order $order, array $items, array $extra = []): Order
    {
        $this->assertTrue(app(OrderUpdateService::class)->update($order, ['items' => $items] + $extra));

        return $order->fresh()->load('items');
    }

    /** @return array<int,array<string,mixed>> */
    private function rows(Order $order): array
    {
        return $order->items()->get()->map(fn ($item) => [
            'id' => $item->id,
            'product_id' => $item->product_id,
            'quantity' => $item->quantity,
            'price' => (float) $item->price,
            'is_gift' => (bool) $item->is_gift,
        ])->all();
    }

    private function payment(Order $order, float $amount, string $status = Payment::STATUS_COMPLETED): Payment
    {
        return Payment::create([
            'order_id' => $order->id, 'provider' => 'cloudpayment', 'amount' => $amount,
            'currency' => 'RUB', 'status' => $status,
        ]);
    }

    // === Сценарии №1, №5, №6: скидки и промокод при правке состава ===

    public function test_percentage_promo_applies_to_a_new_item_and_old_items_keep_their_price(): void
    {
        $a = $this->product(2500);
        $b = $this->product(1000);
        $promo = $this->promo('percentage', 10);
        $order = $this->order(['promo_code_id' => $promo->id]);
        $order->items()->create(['product_id' => $a->id, 'quantity' => 1, 'price' => 2250, 'discount' => 250]);
        $order->update(['total_amount' => 2250, 'total_promo_discount' => 250, 'discount_amount' => 250]);

        $order = $this->save($order, [...$this->rows($order), ['product_id' => $b->id, 'quantity' => 1, 'price' => 1000]]);

        $old = $order->items->firstWhere('product_id', $a->id);
        $new = $order->items->firstWhere('product_id', $b->id);
        $this->assertSame(2250.0, (float) $old->price, 'старая позиция не переоценивается');
        $this->assertSame(900.0, (float) $new->price, 'промокод -10% лёг на новую позицию');
        $this->assertSame(100.0, (float) $new->discount);
        $this->assertSame(3150.0, (float) $order->total_amount);
        $this->assertSame(350.0, (float) $order->total_promo_discount);
        $this->assertSame(0.0, (float) $order->total_items_discount);
        $this->assertSame(350.0, (float) $order->discount_amount);
    }

    public function test_fixed_promo_is_not_spread_over_new_items(): void
    {
        $a = $this->product(2500);
        $b = $this->product(1000);
        $promo = $this->promo('fixed', 300);
        $order = $this->order(['promo_code_id' => $promo->id]);
        $order->items()->create(['product_id' => $a->id, 'quantity' => 1, 'price' => 2200, 'discount' => 300]);
        $order->update(['total_amount' => 2200, 'total_promo_discount' => 300, 'discount_amount' => 300]);

        $order = $this->save($order, [...$this->rows($order), ['product_id' => $b->id, 'quantity' => 1, 'price' => 1000]]);

        $this->assertSame(1000.0, (float) $order->items->firstWhere('product_id', $b->id)->price);
        $this->assertSame(3200.0, (float) $order->total_amount);
        $this->assertSame(300.0, (float) $order->total_promo_discount, 'фиксированная скидка заказа не растёт');
    }

    public function test_new_item_with_a_manual_price_gets_no_promo(): void
    {
        $b = $this->product(1000);
        $promo = $this->promo('percentage', 10);
        $order = $this->order(['promo_code_id' => $promo->id]);

        $order = $this->save($order, [['product_id' => $b->id, 'quantity' => 1, 'price' => 700]]);

        $this->assertSame(700.0, (float) $order->items->first()->price);
        $this->assertSame(0.0, (float) $order->total_promo_discount);
    }

    public function test_deleting_an_item_removes_its_discount_from_the_summary(): void
    {
        $a = $this->product(1000, 100);
        $b = $this->product(2000, 400);
        $order = $this->order();
        $order = $this->save($order, [
            ['product_id' => $a->id, 'quantity' => 1, 'price' => 1000],
            ['product_id' => $b->id, 'quantity' => 2, 'price' => 2000],
        ]);
        $this->assertSame(900.0 + 3200.0, (float) $order->total_amount);
        $this->assertSame(100.0 + 800.0, (float) $order->total_items_discount);

        $rows = array_values(array_filter($this->rows($order), fn ($row) => $row['product_id'] === $a->id));
        $order = $this->save($order, $rows);

        $this->assertSame(1, $order->items->count());
        $this->assertSame(900.0, (float) $order->total_amount);
        $this->assertSame(100.0, (float) $order->total_items_discount, 'скидка удалённой позиции ушла из сводки');
        $this->assertSame(100.0, (float) $order->discount_amount);
    }

    public function test_deleting_an_item_reduces_the_promo_discount(): void
    {
        $a = $this->product(1000);
        $b = $this->product(2000);
        $promo = $this->promo('percentage', 10);
        $order = $this->order(['promo_code_id' => $promo->id]);
        $order->items()->create(['product_id' => $a->id, 'quantity' => 1, 'price' => 900, 'discount' => 100]);
        $order->items()->create(['product_id' => $b->id, 'quantity' => 1, 'price' => 1800, 'discount' => 200]);
        $order->update(['total_amount' => 2700, 'total_promo_discount' => 300, 'discount_amount' => 300]);

        $keep = array_values(array_filter($this->rows($order), fn ($row) => $row['product_id'] === $a->id));
        $order = $this->save($order, $keep);

        $this->assertSame(900.0, (float) $order->total_amount);
        $this->assertSame(100.0, (float) $order->total_promo_discount);
        $this->assertSame(0.0, (float) $order->total_items_discount);
    }

    public function test_replacing_the_only_item_moves_the_auto_discount_to_the_new_item(): void
    {
        $old = $this->product(1000, 100);
        $new = $this->product(3000, 500);
        $order = $this->order();
        $order = $this->save($order, [['product_id' => $old->id, 'quantity' => 1, 'price' => 1000]]);
        $this->assertSame(900.0, (float) $order->total_amount);

        // Менеджер заменил товар: у строки прежний id, но товар другой.
        $rowId = $order->items->first()->id;
        $order = $this->save($order, [['id' => $rowId, 'product_id' => $new->id, 'quantity' => 1, 'price' => 3000]]);

        $this->assertSame(1, $order->items->count());
        $this->assertSame($new->id, $order->items->first()->product_id);
        $this->assertSame(2500.0, (float) $order->total_amount);
        $this->assertSame(500.0, (float) $order->total_items_discount, 'скидка старого товара ушла, новая применилась');
    }

    public function test_replacing_one_of_two_items_keeps_the_other_untouched(): void
    {
        $keep = $this->product(1000, 100);
        $gone = $this->product(2000, 200);
        $new = $this->product(4000, 1000);
        $order = $this->save($this->order(), [
            ['product_id' => $keep->id, 'quantity' => 1, 'price' => 1000],
            ['product_id' => $gone->id, 'quantity' => 1, 'price' => 2000],
        ]);
        $this->assertSame(900.0 + 1800.0, (float) $order->total_amount);

        $keepRow = collect($this->rows($order))->firstWhere('product_id', $keep->id);
        $order = $this->save($order, [$keepRow, ['product_id' => $new->id, 'quantity' => 1, 'price' => 4000]]);

        $this->assertSame(900.0 + 3000.0, (float) $order->total_amount);
        $this->assertSame(100.0 + 1000.0, (float) $order->total_items_discount);
    }

    public function test_manual_discount_without_matching_items_is_detached_when_the_item_is_removed(): void
    {
        $a = $this->product(1000);
        $b = $this->product(2000);
        $discount = Discount::create([
            'name' => 'Manual '.uniqid(), 'type' => 'percentage', 'value' => 10, 'is_active' => true,
            'customer_type' => Discount::CUSTOMER_TYPE_ALL, 'discount_type' => 'specific',
        ]);
        $discount->products()->attach($a->id);

        $order = $this->save($this->order(), [
            ['product_id' => $a->id, 'quantity' => 1, 'price' => 1000],
            ['product_id' => $b->id, 'quantity' => 1, 'price' => 2000],
        ]);
        $order->appliedDiscounts()->attach($discount->id, ['applied_amount' => 0, 'position' => 0]);
        app(\App\Services\Order\OrderDiscountService::class)->recalculate($order->fresh());
        $order = $order->fresh()->load('items');
        $this->assertSame(900.0 + 2000.0, (float) $order->total_amount);

        $keep = array_values(array_filter($this->rows($order), fn ($row) => $row['product_id'] === $b->id));
        $order = $this->save($order, $keep);

        $this->assertSame(0, $order->appliedDiscounts()->count(), 'скидка снята: подходящих товаров нет');
        $this->assertSame(2000.0, (float) $order->total_amount);
        $this->assertSame(0.0, (float) $order->total_items_discount);
    }

    public function test_attached_manual_discount_applies_to_a_new_matching_item(): void
    {
        $a = $this->product(1000);
        $b = $this->product(2000);
        $discount = Discount::create([
            'name' => 'Manual all '.uniqid(), 'type' => 'percentage', 'value' => 10, 'is_active' => true,
            'customer_type' => Discount::CUSTOMER_TYPE_ALL, 'discount_type' => 'all',
        ]);
        $order = $this->save($this->order(), [['product_id' => $a->id, 'quantity' => 1, 'price' => 1000]]);
        $order->appliedDiscounts()->attach($discount->id, ['applied_amount' => 0, 'position' => 0]);
        app(\App\Services\Order\OrderDiscountService::class)->recalculate($order->fresh());
        $order = $order->fresh()->load('items');
        $this->assertSame(900.0, (float) $order->total_amount);

        $order = $this->save($order, [...$this->rows($order), ['product_id' => $b->id, 'quantity' => 1, 'price' => 2000]]);

        $this->assertSame(900.0, (float) $order->items->firstWhere('product_id', $a->id)->price);
        $this->assertSame(1800.0, (float) $order->items->firstWhere('product_id', $b->id)->price);
        $this->assertSame(300.0, (float) $order->total_items_discount);
    }

    // === Сценарий №3: подарок ===

    public function test_gift_keeps_its_flag_price_and_promotion_when_items_are_saved(): void
    {
        $paid = $this->product(1000);
        $gift = $this->product(500);
        $order = $this->order();
        $order->items()->create(['product_id' => $paid->id, 'quantity' => 1, 'price' => 1000, 'discount' => 0]);
        $order->items()->create(['product_id' => $gift->id, 'quantity' => 1, 'price' => 0, 'discount' => 0, 'is_gift' => true]);

        // Старая админка не шлёт id и is_gift: подарок узнаём по товару и нулевой цене.
        $order = $this->save($order, [
            ['product_id' => $paid->id, 'quantity' => 2, 'price' => 1000],
            ['product_id' => $gift->id, 'quantity' => 1, 'price' => 0],
        ]);

        $giftRow = $order->items->firstWhere('product_id', $gift->id);
        $this->assertTrue((bool) $giftRow->is_gift);
        $this->assertSame(0.0, (float) $giftRow->price);
        $this->assertSame(2000.0, (float) $order->total_amount);
    }

    public function test_gift_and_paid_row_of_the_same_product_are_not_mixed_up(): void
    {
        $product = $this->product(1000);
        $order = $this->order();
        $paid = $order->items()->create(['product_id' => $product->id, 'quantity' => 1, 'price' => 1000, 'discount' => 0]);
        $gift = $order->items()->create(['product_id' => $product->id, 'quantity' => 1, 'price' => 0, 'discount' => 0, 'is_gift' => true]);

        $order = $this->save($order, [
            ['id' => $paid->id, 'product_id' => $product->id, 'quantity' => 3, 'price' => 1000, 'is_gift' => false],
            ['id' => $gift->id, 'product_id' => $product->id, 'quantity' => 1, 'price' => 0, 'is_gift' => true],
        ]);

        $this->assertSame(2, $order->items->count());
        $this->assertSame(3, (int) $order->items->firstWhere('id', $paid->id)->quantity);
        $this->assertFalse((bool) $order->items->firstWhere('id', $paid->id)->is_gift);
        $this->assertTrue((bool) $order->items->firstWhere('id', $gift->id)->is_gift);
        $this->assertSame(3000.0, (float) $order->total_amount);
    }

    public function test_gift_price_cannot_be_raised_by_a_regular_save(): void
    {
        $gift = $this->product(500);
        $order = $this->order();
        $row = $order->items()->create(['product_id' => $gift->id, 'quantity' => 1, 'price' => 0, 'discount' => 0, 'is_gift' => true, 'promotion_id' => null]);

        $order = $this->save($order, [['id' => $row->id, 'product_id' => $gift->id, 'quantity' => 1, 'price' => 500, 'is_gift' => true]]);

        $this->assertSame(0.0, (float) $order->items->first()->price);
    }

    public function test_saving_items_keeps_row_ids(): void
    {
        $a = $this->product(1000);
        $order = $this->save($this->order(), [['product_id' => $a->id, 'quantity' => 1, 'price' => 1000]]);
        $rowId = $order->items->first()->id;

        $order = $this->save($order, [['id' => $rowId, 'product_id' => $a->id, 'quantity' => 2, 'price' => 1000]]);

        $this->assertSame($rowId, $order->items->first()->id);
        $this->assertSame(2, (int) $order->items->first()->quantity);
    }

    // === Сценарии №2 и №7: бесплатная доставка при смене состава ===

    public function test_delivery_becomes_free_when_items_reach_the_threshold_and_back(): void
    {
        FreeShippingRule::create(['name' => 'ES rule', 'is_active' => true, 'priority' => 0, 'min_order_amount' => 5000]);
        app(\App\Services\Delivery\FreeShippingService::class)->flushCache();

        $a = $this->product(2500);
        $b = $this->product(2500);
        $order = $this->order(['delivery_cost' => 500, 'total_amount' => 3000]);
        $order->items()->create(['product_id' => $a->id, 'quantity' => 1, 'price' => 2500, 'discount' => 0]);

        $order = $this->save($order, [...$this->rows($order), ['product_id' => $b->id, 'quantity' => 1, 'price' => 2500]]);
        $this->assertSame(0.0, (float) $order->delivery_cost);
        $this->assertSame(500.0, (float) $order->delivery_cost_original);
        $this->assertSame(5000.0, (float) $order->total_amount);

        $onlyA = array_values(array_filter($this->rows($order), fn ($row) => $row['product_id'] === $a->id));
        $order = $this->save($order, $onlyA);
        $this->assertSame(500.0, (float) $order->delivery_cost);
        $this->assertSame(3000.0, (float) $order->total_amount);
    }

    // === Запрет правки состава с «Отгружен» (Q4) ===

    public function test_composition_gate_compares_values_not_keys(): void
    {
        $a = $this->product(1000);
        $promo = $this->promo();
        $order = $this->order(['status' => OrderStatus::SHIPPED, 'promo_code_id' => $promo->id, 'delivery_cost' => 300]);
        $order->items()->create(['product_id' => $a->id, 'quantity' => 1, 'price' => 1000, 'discount' => 0]);
        $service = app(OrderUpdateService::class);

        // Админка шлёт позиции, промокод и доставку при любом сохранении: без изменений — это не правка состава.
        $same = ['items' => [['product_id' => $a->id, 'quantity' => 1, 'price' => 1000]], 'promo_code' => $promo->code, 'delivery_cost' => 300, 'status' => 'delivered'];
        $this->assertNull($service->compositionLockedReason($order, $same));

        $this->assertNotNull($service->compositionLockedReason($order, ['items' => [['product_id' => $a->id, 'quantity' => 2, 'price' => 1000]]]));
        $this->assertNotNull($service->compositionLockedReason($order, ['items' => [['product_id' => $a->id, 'quantity' => 1, 'price' => 900]]]));
        $this->assertNotNull($service->compositionLockedReason($order, ['promo_code' => '']));
        $this->assertNotNull($service->compositionLockedReason($order, ['promo_code' => 'OTHER']));
        $this->assertNotNull($service->compositionLockedReason($order, ['delivery_cost' => 0]));
        $this->assertNull($service->compositionLockedReason($order, ['notes' => 'комментарий', 'seller_comment' => 'x']));
    }

    public function test_composition_is_open_only_in_new_approved_and_processing(): void
    {
        $service = app(OrderUpdateService::class);
        foreach ([OrderStatus::NEW, OrderStatus::APPROVED, OrderStatus::PROCESSING] as $status) {
            $this->assertFalse($service->isCompositionLocked($this->order(['status' => $status])), $status->value);
        }
        foreach ([OrderStatus::SHIPPED, OrderStatus::DELIVERED, OrderStatus::CANCELLED, OrderStatus::PRODUCT_RETURN, OrderStatus::RETURN_PAYMENT] as $status) {
            $this->assertTrue($service->isCompositionLocked($this->order(['status' => $status])), $status->value);
        }
    }

    public function test_api_rejects_items_change_of_a_shipped_order_but_allows_status_change(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $a = $this->product(1000);
        $order = $this->order(['status' => OrderStatus::SHIPPED, 'total_amount' => 1000]);
        $order->items()->create(['product_id' => $a->id, 'quantity' => 1, 'price' => 1000, 'discount' => 0]);

        $this->putJson('/api/orders/'.$order->id, ['items' => [['product_id' => $a->id, 'quantity' => 5, 'price' => 1000]]])
            ->assertStatus(422)
            ->assertJsonPath('message', OrderUpdateService::COMPOSITION_LOCKED_MESSAGE);
        $this->assertSame(1, (int) $order->items()->first()->quantity);

        $this->putJson('/api/orders/'.$order->id, [
            'items' => [['product_id' => $a->id, 'quantity' => 1, 'price' => 1000]],
            'status' => 'delivered',
        ])->assertOk();
        $this->assertSame(OrderStatus::DELIVERED, $order->fresh()->status);
    }

    public function test_items_endpoints_follow_the_same_gate_and_recalculation(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $a = $this->product(1000);
        $b = $this->product(2000, 400);
        $order = $this->order(['status' => OrderStatus::NEW, 'total_amount' => 1000]);
        $order->items()->create(['product_id' => $a->id, 'quantity' => 1, 'price' => 1000, 'discount' => 0]);

        $this->postJson('/api/orders/'.$order->id.'/items', ['items' => [['product_id' => $b->id, 'quantity' => 1, 'price' => 2000]]])
            ->assertOk();
        $order->refresh();
        $this->assertSame(2600.0, (float) $order->total_amount, 'автоскидка новой позиции применена общим путём');
        $this->assertSame(400.0, (float) $order->total_items_discount);

        $newRow = $order->items()->where('product_id', $b->id)->first();
        $this->deleteJson('/api/orders/'.$order->id.'/items/'.$newRow->id)->assertOk();
        $order->refresh();
        $this->assertSame(1000.0, (float) $order->total_amount);
        $this->assertSame(0.0, (float) $order->total_items_discount);

        $order->update(['status' => OrderStatus::SHIPPED]);
        $this->postJson('/api/orders/'.$order->id.'/items', ['items' => [['product_id' => $b->id, 'quantity' => 1, 'price' => 2000]]])
            ->assertStatus(422);
    }

    // === Баланс оплаты ===

    public function test_balance_to_pay_after_the_total_grows(): void
    {
        $order = $this->order(['payment_status' => PaymentStatus::PAID, 'total_amount' => 5000]);
        $this->payment($order, 3000);

        $balance = app(OrderPaymentBalance::class)->forOrder($order);

        $this->assertSame(3000.0, $balance['paid']);
        $this->assertSame(2000.0, $balance['balance']);
        $this->assertSame('to_pay', $balance['state']);
        $this->assertSame(2000.0, app(OrderPaymentBalance::class)->amountDue($order));
    }

    public function test_balance_to_refund_after_the_total_shrinks_and_partial_refund_settles_it(): void
    {
        $order = $this->order(['payment_status' => PaymentStatus::PAID, 'total_amount' => 2750]);
        $payment = $this->payment($order, 3000);
        $service = app(OrderPaymentBalance::class);

        $this->assertSame(-250.0, $service->forOrder($order)['balance']);
        $this->assertSame(250.0, $service->amountToRefund($order));

        PaymentRefund::create(['payment_id' => $payment->id, 'order_id' => $order->id, 'amount' => 250, 'source' => 'manual']);

        $balance = $service->forOrder($order);
        $this->assertSame(250.0, $balance['refunded']);
        $this->assertSame(2750.0, $balance['net_paid']);
        $this->assertSame('settled', $balance['state']);
        $this->assertSame(250.0, $payment->fresh()->refundedAmount());
        $this->assertSame(2750.0, $payment->fresh()->refundableAmount());
    }

    public function test_paid_order_without_payments_is_paid_outside_the_system(): void
    {
        $order = $this->order(['payment_status' => PaymentStatus::PAID, 'total_amount' => 4200]);

        $balance = app(OrderPaymentBalance::class)->forOrder($order);

        $this->assertTrue($balance['outside_system']);
        $this->assertSame(0.0, $balance['balance']);
        $this->assertSame('settled', $balance['state']);
    }

    public function test_unpaid_order_has_no_balance_and_pending_payments_do_not_count(): void
    {
        $order = $this->order(['payment_status' => PaymentStatus::PENDING, 'total_amount' => 1000]);
        $this->payment($order, 1000, Payment::STATUS_PENDING);
        $this->payment($order, 1000, Payment::STATUS_FAILED);

        $balance = app(OrderPaymentBalance::class)->forOrder($order);

        $this->assertNull($balance['balance']);
        $this->assertSame('none', $balance['state']);
        $this->assertSame(0.0, $balance['paid']);
    }

    public function test_fully_refunded_payment_row_counts_as_zero_paid_and_closed_orders_have_no_balance(): void
    {
        $order = $this->order(['payment_status' => PaymentStatus::PAID, 'total_amount' => 1000]);
        $payment = $this->payment($order, 1000, Payment::STATUS_REFUNDED);
        PaymentRefund::create(['payment_id' => $payment->id, 'order_id' => $order->id, 'amount' => 1000, 'source' => 'legacy']);
        $service = app(OrderPaymentBalance::class);

        $balance = $service->forOrder($order);
        $this->assertSame(0.0, $balance['net_paid']);
        $this->assertSame(1000.0, $balance['balance']);

        $order->update(['status' => OrderStatus::RETURN_PAYMENT, 'payment_status' => PaymentStatus::REFUNDED]);
        $this->assertNull($service->forOrder($order->fresh())['balance']);
    }

    public function test_provider_refund_id_is_unique_so_a_webhook_cannot_double_a_refund(): void
    {
        $order = $this->order(['payment_status' => PaymentStatus::PAID, 'total_amount' => 1000]);
        $payment = $this->payment($order, 1000);
        PaymentRefund::create(['payment_id' => $payment->id, 'order_id' => $order->id, 'amount' => 100, 'source' => 'api', 'provider_refund_id' => 'cp-1']);

        $this->expectException(\Illuminate\Database\QueryException::class);
        PaymentRefund::create(['payment_id' => $payment->id, 'order_id' => $order->id, 'amount' => 100, 'source' => 'webhook', 'provider_refund_id' => 'cp-1']);
    }

    public function test_history_records_the_amount_to_pay_after_a_paid_order_grows(): void
    {
        $a = $this->product(2500);
        $b = $this->product(2500);
        $order = $this->order(['payment_status' => PaymentStatus::PAID, 'total_amount' => 2500]);
        $order->items()->create(['product_id' => $a->id, 'quantity' => 1, 'price' => 2500, 'discount' => 0]);
        $this->payment($order, 2500);

        $order = $this->save($order, [...$this->rows($order), ['product_id' => $b->id, 'quantity' => 1, 'price' => 2500]]);

        $this->assertSame(5000.0, (float) $order->total_amount);
        $this->assertSame(PaymentStatus::PAID, $order->payment_status, 'статус оплаты сам не меняется');
        $note = $order->history()->where('description', 'like', 'Сумма заказа изменена%')->latest('id')->first();
        $this->assertNotNull($note);
        $this->assertStringContainsString('К доплате 2', $note->description);
    }

    // === Сценарий №3: подарок от магазина ===

    private function stockOf(Product $product): float
    {
        return (float) Product::query()->whereKey($product->id)->value('stock_quantity');
    }

    private function giftRow(Product $product, int $quantity = 1, string $reason = 'Компенсация за задержку'): array
    {
        return ['product_id' => $product->id, 'quantity' => $quantity, 'price' => (float) $product->price, 'is_gift' => true, 'gift_reason' => $reason];
    }

    public function test_shop_gift_is_added_for_free_with_stock_write_off_and_history_reason(): void
    {
        $paid = $this->product(30000);
        $gift = $this->product(900);
        $order = $this->order(['payment_status' => PaymentStatus::PAID, 'total_amount' => 30000]);
        $order->items()->create(['product_id' => $paid->id, 'quantity' => 1, 'price' => 30000, 'discount' => 0]);
        $this->payment($order, 30000);

        $order = $this->save($order, [...$this->rows($order), $this->giftRow($gift)]);

        $row = $order->items->firstWhere('product_id', $gift->id);
        $this->assertTrue((bool) $row->is_gift);
        $this->assertNull($row->promotion_id);
        $this->assertSame(0.0, (float) $row->price);
        $this->assertSame(0.0, (float) $row->discount);
        $this->assertSame(30000.0, (float) $order->total_amount, 'итог не изменился, доплаты нет');
        $this->assertSame(99.0, $this->stockOf($gift), 'остаток списан как у подарка акции');
        $note = $order->history()->where('description', 'like', 'Подарок от магазина:%')->first();
        $this->assertNotNull($note);
        $this->assertStringContainsString('Причина: Компенсация за задержку', $note->description);
        $this->assertSame('settled', app(OrderPaymentBalance::class)->forOrder($order)['state']);
    }

    public function test_shop_gift_does_not_count_for_free_shipping_and_takes_no_discounts(): void
    {
        FreeShippingRule::create(['name' => 'ES gift rule', 'is_active' => true, 'priority' => 0, 'min_order_amount' => 5000]);
        app(\App\Services\Delivery\FreeShippingService::class)->flushCache();
        $paid = $this->product(3000);
        $gift = $this->product(4000, 500);
        $promo = $this->promo('percentage', 10);
        $order = $this->order(['delivery_cost' => 500, 'total_amount' => 3500, 'promo_code_id' => $promo->id]);
        $order->items()->create(['product_id' => $paid->id, 'quantity' => 1, 'price' => 3000, 'discount' => 0]);

        $order = $this->save($order, [...$this->rows($order), $this->giftRow($gift)]);

        $this->assertSame(500.0, (float) $order->delivery_cost, 'подарок не набирает порог бесплатной доставки');
        $this->assertSame(0.0, (float) $order->items->firstWhere('product_id', $gift->id)->price);
        $this->assertSame(3500.0, (float) $order->total_amount);
    }

    public function test_shop_gift_without_a_reason_is_refused_and_nothing_changes(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $paid = $this->product(1000);
        $gift = $this->product(500);
        $order = $this->order(['total_amount' => 1000]);
        $order->items()->create(['product_id' => $paid->id, 'quantity' => 1, 'price' => 1000, 'discount' => 0]);

        foreach (['', '   '] as $reason) {
            $this->putJson('/api/orders/'.$order->id, ['items' => [...$this->rows($order), $this->giftRow($gift, 1, $reason)]])
                ->assertStatus(422)
                ->assertJsonPath('message', 'Укажите причину подарка: она попадёт в историю заказа.');
        }

        $this->assertSame(1, $order->items()->count());
        $this->assertSame(100.0, $this->stockOf($gift));
    }

    public function test_shop_gift_is_refused_when_there_is_not_enough_stock(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $paid = $this->product(1000);
        $gift = $this->product(500);
        Product::query()->whereKey($gift->id)->update(['stock_quantity' => 1]);
        $order = $this->order(['total_amount' => 1000]);
        $order->items()->create(['product_id' => $paid->id, 'quantity' => 1, 'price' => 1000, 'discount' => 0]);

        $response = $this->putJson('/api/orders/'.$order->id, ['items' => [...$this->rows($order), $this->giftRow($gift, 2)]]);

        $response->assertStatus(422);
        $this->assertStringContainsString('нет в наличии', $response->json('message'));
        $this->assertSame(1, $order->items()->count());
        $this->assertSame(1.0, $this->stockOf($gift));
    }

    public function test_shop_gift_quantity_change_adjusts_stock_by_the_difference(): void
    {
        $paid = $this->product(1000);
        $gift = $this->product(500);
        $order = $this->save($this->order(), [['product_id' => $paid->id, 'quantity' => 1, 'price' => 1000], $this->giftRow($gift, 2)]);
        $this->assertSame(98.0, $this->stockOf($gift));
        $rows = array_map(fn ($row) => $row['is_gift'] ? [...$row, 'quantity' => 3] : $row, $this->rows($order));

        $order = $this->save($order, $rows);
        $this->assertSame(97.0, $this->stockOf($gift));

        $rows = array_map(fn ($row) => $row['is_gift'] ? [...$row, 'quantity' => 1] : $row, $this->rows($order));
        $this->save($order, $rows);
        $this->assertSame(99.0, $this->stockOf($gift));
    }

    public function test_removing_a_shop_gift_returns_the_stock_and_logs_it(): void
    {
        $paid = $this->product(1000);
        $gift = $this->product(500);
        $order = $this->save($this->order(), [['product_id' => $paid->id, 'quantity' => 1, 'price' => 1000], $this->giftRow($gift, 2)]);
        $this->assertSame(98.0, $this->stockOf($gift));

        $order = $this->save($order, array_values(array_filter($this->rows($order), fn ($row) => ! $row['is_gift'])));

        $this->assertSame(1, $order->items->count());
        $this->assertSame(100.0, $this->stockOf($gift));
        $this->assertTrue($order->history()->where('description', 'like', 'Подарок от магазина удалён%')->exists());
    }

    public function test_turning_a_shop_gift_into_a_paid_line_prices_it_from_the_catalog_and_returns_stock(): void
    {
        $paid = $this->product(1000);
        $gift = $this->product(500, 100);
        $order = $this->save($this->order(), [['product_id' => $paid->id, 'quantity' => 1, 'price' => 1000], $this->giftRow($gift)]);
        $this->assertSame(1000.0, (float) $order->total_amount);

        $rows = array_map(fn ($row) => $row['is_gift'] ? [...$row, 'is_gift' => false, 'price' => 500.0] : $row, $this->rows($order));
        $order = $this->save($order, $rows);

        $row = $order->items->firstWhere('product_id', $gift->id);
        $this->assertFalse((bool) $row->is_gift);
        $this->assertSame(400.0, (float) $row->price, 'каталожная цена со скидкой товара');
        $this->assertSame(1400.0, (float) $order->total_amount);
        $this->assertSame(100.0, $this->stockOf($gift));
    }

    public function test_an_existing_paid_line_can_be_turned_into_a_gift_with_a_reason(): void
    {
        $a = $this->product(1000);
        $b = $this->product(700);
        $order = $this->save($this->order(), [['product_id' => $a->id, 'quantity' => 1, 'price' => 1000], ['product_id' => $b->id, 'quantity' => 1, 'price' => 700]]);

        $rows = array_map(fn ($row) => $row['product_id'] === $b->id ? [...$row, 'is_gift' => true, 'gift_reason' => 'Бракованный товар, заменили'] : $row, $this->rows($order));
        $order = $this->save($order, $rows);

        $this->assertTrue((bool) $order->items->firstWhere('product_id', $b->id)->is_gift);
        $this->assertSame(1000.0, (float) $order->total_amount);
        $this->assertSame(99.0, $this->stockOf($b));
    }

    public function test_promotion_gift_cannot_be_turned_paid_and_its_removal_leaves_stock_alone(): void
    {
        $paid = $this->product(1000);
        $gift = $this->product(500);
        $order = $this->order();
        $order->items()->create(['product_id' => $paid->id, 'quantity' => 1, 'price' => 1000, 'discount' => 0]);
        $promoGift = $order->items()->create(['product_id' => $gift->id, 'quantity' => 1, 'price' => 0, 'discount' => 0, 'is_gift' => true, 'promotion_id' => null]);
        // Подарок акции: привязан к акции (подарок без акции считался бы подарком от магазина).
        $promotionId = \Illuminate\Support\Facades\DB::table('promotions')->insertGetId([
            'name' => 'ES promo '.uniqid(), 'min_purchase_amount' => 0, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $promoGift->update(['promotion_id' => $promotionId]);

        $order = $this->save($order, [...array_map(fn ($row) => $row['is_gift'] ? [...$row, 'is_gift' => false, 'price' => 500.0] : $row, $this->rows($order))]);
        $this->assertTrue((bool) $order->items->firstWhere('product_id', $gift->id)->is_gift, 'подарок акции остаётся подарком');
        $this->assertSame(0.0, (float) $order->items->firstWhere('product_id', $gift->id)->price);

        $order = $this->save($order, array_values(array_filter($this->rows($order), fn ($row) => ! $row['is_gift'])));
        $this->assertSame(100.0, $this->stockOf($gift), 'остаток подарка акции не трогаем');
    }

    public function test_gift_of_the_same_product_as_a_paid_line_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product(1000);
        $order = $this->save($this->order(), [['product_id' => $product->id, 'quantity' => 1, 'price' => 1000]]);

        $response = $this->putJson('/api/orders/'.$order->id, ['items' => [...$this->rows($order), $this->giftRow($product)]]);

        $response->assertStatus(422);
        $this->assertStringContainsString('нельзя держать в заказе одновременно платной позицией и подарком', $response->json('message'));
        $this->assertSame(1, $order->items()->count());
        $this->assertSame(100.0, $this->stockOf($product), 'остаток не списан');
    }

    public function test_paid_line_of_a_product_that_is_already_a_gift_is_refused_too(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $paid = $this->product(1000);
        $gift = $this->product(500);
        $order = $this->save($this->order(), [['product_id' => $paid->id, 'quantity' => 1, 'price' => 1000], $this->giftRow($gift)]);

        // Менеджер добавляет тот же товар платной позицией (кнопка «Позиция»).
        $this->putJson('/api/orders/'.$order->id, ['items' => [...$this->rows($order), ['product_id' => $gift->id, 'quantity' => 1, 'price' => 500, 'is_gift' => false]]])
            ->assertStatus(422);
        $this->assertSame(2, $order->items()->count());
    }

    public function test_gift_of_another_variant_of_the_same_product_is_allowed(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = Product::create([
            'name' => 'Variants test '.uniqid(), 'slug' => 'variants-test-'.uniqid(), 'price' => 1000,
            'currency' => 'RUB', 'is_active' => true, 'has_variants' => true, 'stock_quantity' => 100,
        ]);
        $variant = fn (string $name) => \App\Models\ProductVariant::create([
            'product_id' => $product->id, 'name' => $name, 'sku' => 'var-'.uniqid(), 'price' => 1000, 'stock_quantity' => 50, 'is_active' => true,
        ]);
        $m = $variant('M');
        $l = $variant('L');
        $order = $this->order();
        $order->items()->create(['product_id' => $product->id, 'product_variant_id' => $m->id, 'quantity' => 1, 'price' => 1000, 'discount' => 0]);
        $order->update(['total_amount' => 1000]);

        $this->putJson('/api/orders/'.$order->id, ['items' => [
            ...$this->rows($order),
            ['product_id' => $product->id, 'product_variant_id' => $l->id, 'quantity' => 1, 'price' => 1000, 'is_gift' => true, 'gift_reason' => 'Другой размер'],
        ]])->assertOk();
        $this->assertSame(2, $order->items()->count());

        // А тот же размер M подарком уже нельзя.
        $this->putJson('/api/orders/'.$order->id, ['items' => [
            ...array_map(fn ($row) => [...$row, 'product_variant_id' => $row['product_id'] === $product->id && ! $row['is_gift'] ? $m->id : $l->id], $this->rows($order->fresh())),
            ['product_id' => $product->id, 'product_variant_id' => $m->id, 'quantity' => 1, 'price' => 1000, 'is_gift' => true, 'gift_reason' => 'Тот же размер'],
        ]])->assertStatus(422);
    }

    public function test_old_pairs_do_not_block_unrelated_saves_and_promotion_gifts_are_not_checked(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product(1000);
        $order = $this->order(['total_amount' => 1000]);
        $order->items()->create(['product_id' => $product->id, 'quantity' => 1, 'price' => 1000, 'discount' => 0]);
        $promotionId = \Illuminate\Support\Facades\DB::table('promotions')->insertGetId([
            'name' => 'ES promo '.uniqid(), 'min_purchase_amount' => 0, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Подарок акции того же товара, что платная позиция: так бывает при оформлении на сайте.
        $order->items()->create(['product_id' => $product->id, 'quantity' => 1, 'price' => 0, 'discount' => 0, 'is_gift' => true, 'promotion_id' => $promotionId]);

        $this->putJson('/api/orders/'.$order->id, ['items' => $this->rows($order), 'notes' => 'правка комментария'])->assertOk();
    }

    public function test_shipped_order_refuses_a_gift_and_a_gift_flag_flip(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $paid = $this->product(1000);
        $gift = $this->product(500);
        $order = $this->order(['status' => OrderStatus::SHIPPED, 'total_amount' => 1000]);
        $row = $order->items()->create(['product_id' => $paid->id, 'quantity' => 1, 'price' => 1000, 'discount' => 0]);

        $this->putJson('/api/orders/'.$order->id, ['items' => [$this->rows($order)[0], $this->giftRow($gift)]])
            ->assertStatus(422)->assertJsonPath('message', OrderUpdateService::COMPOSITION_LOCKED_MESSAGE);

        $this->putJson('/api/orders/'.$order->id, ['items' => [[...$this->rows($order)[0], 'is_gift' => true, 'gift_reason' => 'x']]])
            ->assertStatus(422)->assertJsonPath('message', OrderUpdateService::COMPOSITION_LOCKED_MESSAGE);

        $this->assertFalse((bool) $row->fresh()->is_gift);
        $this->assertSame(100.0, $this->stockOf($gift));
    }

    // === Сводка автоскидок в карточке заказа ===

    private function autoSummary(Order $order): array
    {
        return collect(app(\App\Services\Order\OrderDiscountService::class)->getAutoDiscountsSummary($order->fresh()))
            ->pluck('applied_amount')->all();
    }

    public function test_auto_discount_summary_is_zero_for_a_line_at_full_price(): void
    {
        $product = $this->product(990, 310);
        $order = $this->order();
        // Позиция по полной цене: скидка в каталоге есть, а в заказе её нет.
        $order->items()->create(['product_id' => $product->id, 'quantity' => 1, 'price' => 990, 'discount' => 0]);

        $this->assertSame([0.0], $this->autoSummary($order), 'скидка показывается как «не применена», а не −310');
    }

    public function test_auto_discount_summary_follows_the_line_not_the_current_catalog(): void
    {
        $product = $this->product(1000, 300);
        $order = $this->order();
        // В заказе скидка была 200 ₽, сейчас в каталоге 300 ₽.
        $order->items()->create(['product_id' => $product->id, 'quantity' => 2, 'price' => 800, 'discount' => 200]);

        $this->assertSame([400.0], $this->autoSummary($order));
    }

    public function test_auto_discount_summary_for_a_line_with_the_catalog_discount(): void
    {
        $product = $this->product(1100, 320);
        $order = $this->save($this->order(), [['product_id' => $product->id, 'quantity' => 1, 'price' => 1100]]);

        $this->assertSame([320.0], $this->autoSummary($order));
    }

    // === Q4: у отгруженного заказа сумма не меняется и при правке адреса ===

    public function test_shipped_order_keeps_free_delivery_when_the_address_or_payment_method_changes(): void
    {
        $rule = FreeShippingRule::create(['name' => 'ES locked rule', 'is_active' => true, 'priority' => 0, 'min_order_amount' => 5000]);
        $product = $this->product(6000);
        $make = function (OrderStatus $status) use ($rule, $product) {
            $order = $this->order([
                'status' => $status, 'payment_status' => PaymentStatus::PAID, 'total_amount' => 6000,
                'delivery_cost' => 0, 'delivery_cost_original' => 500, 'free_shipping_rule_id' => $rule->id,
                'payment_method' => 'card_ru',
            ]);
            $order->items()->create(['product_id' => $product->id, 'quantity' => 1, 'price' => 6000, 'discount' => 0]);
            $order->address()->create(['country' => 'Россия', 'city' => 'Москва', 'address' => 'ул. Тестовая, 1']);

            return $order;
        };
        $shipped = $make(OrderStatus::SHIPPED);
        $open = $make(OrderStatus::PROCESSING);

        // Акция бесплатной доставки закончилась уже после отгрузки.
        $rule->update(['is_active' => false]);
        app(\App\Services\Delivery\FreeShippingService::class)->flushCache();

        $edit = ['delivery_address' => ['country' => 'Россия', 'city' => 'Казань', 'address' => 'ул. Новая, 2'], 'payment_method' => 'robokassa'];
        $service = app(OrderUpdateService::class);
        $this->assertNull($service->compositionLockedReason($shipped, $edit), 'адрес и способ оплаты у отгруженного заказа правятся');
        $this->assertTrue($service->update($shipped, $edit));
        $this->assertTrue($service->update($open, $edit));

        $shipped->refresh();
        $this->assertSame(0.0, (float) $shipped->delivery_cost, 'отгруженный заказ не получил платную доставку задним числом');
        $this->assertSame(6000.0, (float) $shipped->total_amount);
        $this->assertSame('Казань', $shipped->address()->first()->city);
        // Открытый заказ по-прежнему пересчитывается по действующим правилам.
        $this->assertSame(500.0, (float) $open->fresh()->delivery_cost);
    }

    // === Сценарий №4: замена товара ===

    public function test_saving_an_empty_item_list_is_refused_instead_of_silently_ignored(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product(1000);
        $order = $this->save($this->order(), [['product_id' => $product->id, 'quantity' => 1, 'price' => 1000]]);

        $this->putJson('/api/orders/'.$order->id, ['items' => []])
            ->assertStatus(422)
            ->assertJsonPath('message', 'В заказе должна остаться хотя бы одна позиция. Чтобы заменить товар, сначала добавьте новый, потом удалите старый.');

        $this->assertSame(1, $order->items()->count());
        // Сохранение без списка позиций (комментарий, статус) по-прежнему проходит.
        $this->putJson('/api/orders/'.$order->id, ['notes' => 'комментарий'])->assertOk();
    }

    public function test_swap_for_a_dearer_item_shows_the_debt_and_for_a_cheaper_one_the_refund(): void
    {
        $old = $this->product(1000);
        $dearer = $this->product(1300);
        $cheaper = $this->product(700);

        foreach ([[$dearer, 'to_pay', 300.0], [$cheaper, 'to_refund', -300.0]] as [$new, $state, $balance]) {
            $order = $this->order(['payment_status' => PaymentStatus::PAID, 'total_amount' => 1000]);
            $order->items()->create(['product_id' => $old->id, 'quantity' => 1, 'price' => 1000, 'discount' => 0]);
            $this->payment($order, 1000);

            // Как в админке: сначала добавили новый товар, потом убрали старый.
            $order = $this->save($order, [...$this->rows($order), ['product_id' => $new->id, 'quantity' => 1, 'price' => (float) $new->price]]);
            $order = $this->save($order, array_values(array_filter($this->rows($order), fn ($row) => $row['product_id'] === $new->id)));

            $result = app(OrderPaymentBalance::class)->forOrder($order);
            $this->assertSame($state, $result['state']);
            $this->assertSame($balance, $result['balance']);
            $this->assertSame(1, $order->items->count());
        }
    }
}
