<?php

namespace Tests\Feature\Order;

use App\Enums\OrderStatus;
use App\Models\Client;
use App\Models\Discount;
use App\Models\FreeShippingRule;
use App\Models\Order;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Order\OrderDiscountService;
use App\Services\Order\OrderReceiptAmounts;
use App\Services\Order\OrderUpdateService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Разовая ручная скидка заказа: новый заказ, карточка, правка состава, копия, видимость. */
class OrderManualDiscountTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        FreeShippingRule::query()->update(['is_active' => false]);
    }

    private function staff(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        return $user;
    }

    private function product(float $price, ?float $autoDiscount = null): Product
    {
        $product = Product::create([
            'name' => 'MD test '.uniqid(), 'slug' => 'md-test-'.uniqid(), 'price' => $price,
            'currency' => 'RUB', 'is_active' => true, 'has_variants' => false, 'stock_quantity' => 100,
        ]);
        if ($autoDiscount !== null) {
            $discount = Discount::create([
                'name' => 'AD '.uniqid(), 'type' => 'fixed', 'value' => $autoDiscount, 'is_active' => true,
                'customer_type' => Discount::CUSTOMER_TYPE_ALL, 'discount_type' => 'specific',
            ]);
            $product->discounts()->attach($discount->id);
        }

        return $product;
    }

    /** @param array<int, array{0: Product, 1: int}> $lines */
    private function order(array $lines, array $attrs = []): Order
    {
        $order = Order::create($attrs + [
            'order_number' => 'MD-'.uniqid(), 'status' => 'new', 'payment_status' => 'pending',
            'total_amount' => 0, 'delivery_cost' => 0, 'created_at' => now(),
        ]);
        foreach ($lines as [$product, $quantity]) {
            $order->items()->create(['product_id' => $product->id, 'quantity' => $quantity, 'price' => $product->price, 'discount' => 0]);
        }
        $order->updateTotalAmount();

        return $order;
    }

    private function add(Order $order, string $type, float $value, string $name = 'Извинение'): Order
    {
        $this->postJson("/api/orders/{$order->id}/manual-discounts", compact('name', 'type', 'value'))->assertOk();

        return $order->fresh();
    }

    private function rows(Order $order): array
    {
        return $order->items()->get()->map(fn ($item) => [
            'id' => $item->id, 'product_id' => $item->product_id, 'quantity' => $item->quantity,
            'price' => (float) $item->price, 'is_gift' => (bool) $item->is_gift,
        ])->all();
    }

    private function save(Order $order, array $items): Order
    {
        $this->assertTrue(app(OrderUpdateService::class)->update($order->fresh(), ['items' => $items]));

        return $order->fresh();
    }

    private function promo(string $behavior, string $type = 'percentage', float $amount = 10): PromoCode
    {
        return PromoCode::create([
            'code' => 'MD'.strtoupper(uniqid()), 'discount_amount' => $amount, 'discount_type' => $type,
            'starts_at' => now()->subDay(), 'expires_at' => now()->addDay(), 'is_active' => true,
            'applies_to_all_clients' => true, 'applies_to_all_products' => true, 'discount_behavior' => $behavior,
        ]);
    }

    private function createPayload(array $lines, array $extra = []): array
    {
        $person = ['first_name' => 'Анна', 'last_name' => 'Тестова', 'phone' => '+79990000000'];

        return $extra + [
            'client_id' => Client::factory()->create()->id,
            'user' => $person,
            'recipient' => $person,
            'delivery_address' => ['country' => 'Россия', 'city' => 'Москва', 'address' => 'Тестовая, 1'],
            'items' => array_map(fn ($line) => ['product_id' => $line[0]->id, 'quantity' => $line[1], 'price' => (float) $line[0]->price], $lines),
            'status' => 'new', 'payment_status' => 'pending', 'payment_method' => 'card',
        ];
    }

    // === Новый заказ ===

    public function test_new_order_is_created_with_several_discounts_applied_in_turn(): void
    {
        $user = $this->staff();
        $response = $this->postJson('/api/orders', $this->createPayload([[$this->product(7900), 1], [$this->product(1260), 1]], [
            'manual_discounts' => [
                ['name' => 'Постоянный клиент', 'type' => 'percentage', 'value' => 10],
                ['name' => 'Извинение', 'type' => 'fixed', 'value' => 500],
            ],
        ]))->assertStatus(201);

        $order = Order::findOrFail($response->json('order.id'));
        // 9160 − 10% = 8244, затем −500 ₽ со всего заказа.
        $this->assertSame(7744.0, (float) $order->total_amount - (float) $order->delivery_cost);
        $this->assertSame(1416.0, (float) $order->total_items_discount);
        $this->assertSame(1416.0, (float) $order->discount_amount);
        $this->assertSame([916.0, 500.0], $order->manualDiscounts->map(fn ($d) => (float) $d->applied_amount)->all());
        $this->assertSame([$user->id, $user->id], $order->manualDiscounts->pluck('created_by')->all());

        $receipt = app(OrderReceiptAmounts::class)->forOrder($order->load('items'));
        $this->assertSame([9160.0, 1416.0], [$receipt['subtotal'], $receipt['discount']]);
    }

    public function test_free_shipping_threshold_counts_the_amount_after_the_discount(): void
    {
        $this->staff();
        FreeShippingRule::create(['name' => 'T', 'is_active' => true, 'min_order_amount' => 5000, 'priority' => 1]);
        $lines = [[$this->product(5200), 1]];
        $delivery = ['delivery_data' => ['price' => 300]];

        $plain = $this->postJson('/api/orders', $this->createPayload($lines, $delivery))->assertStatus(201)->json('order.id');
        $discounted = $this->postJson('/api/orders', $this->createPayload($lines, $delivery + [
            'manual_discounts' => [['name' => 'С', 'type' => 'fixed', 'value' => 500]],
        ]))->assertStatus(201)->json('order.id');

        $this->assertNotNull(Order::find($plain)->free_shipping_rule_id);
        $this->assertNull(Order::find($discounted)->free_shipping_rule_id);
    }

    public function test_a_customer_cannot_give_themselves_a_discount(): void
    {
        $payload = $this->createPayload([[$this->product(1000), 1]], [
            'manual_discounts' => [['name' => 'Хочу', 'type' => 'percentage', 'value' => 99]],
        ]);
        $payload['user']['email'] = 'buyer@example.com';
        $this->postJson('/api/public/orders', $payload)->assertStatus(422)->assertJsonValidationErrors('manual_discounts');

        Sanctum::actingAs(Client::factory()->create());
        // Создание заказа в админке — только для сотрудников (EnsureStaff), до проверки полей дело не доходит.
        $this->postJson('/api/orders', $payload)->assertForbidden();

        $order = $this->order([[$this->product(1000), 1]]);
        $this->assertContains($this->postJson("/api/orders/{$order->id}/manual-discounts", ['name' => 'Хочу', 'type' => 'fixed', 'value' => 900])->status(), [401, 403]);
        $this->assertSame(1000.0, (float) $order->fresh()->total_amount);
    }

    public function test_wrong_values_are_refused_with_a_clear_message(): void
    {
        $this->staff();
        $order = $this->order([[$this->product(1000), 1]]);
        $url = "/api/orders/{$order->id}/manual-discounts";

        $this->postJson($url, ['name' => '', 'type' => 'fixed', 'value' => 10])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->postJson($url, ['name' => 'А', 'type' => 'fixed', 'value' => 0])->assertStatus(422)->assertJsonValidationErrors('value');
        $this->postJson($url, ['name' => 'А', 'type' => 'percentage', 'value' => 101])->assertStatus(422)->assertJsonValidationErrors('value');
        $this->postJson($url, ['name' => 'А', 'type' => 'points', 'value' => 10])->assertStatus(422)->assertJsonValidationErrors('type');
        $this->postJson('/api/orders', $this->createPayload([[$this->product(1000), 1]], [
            'manual_discounts' => [['name' => 'А', 'type' => 'percentage', 'value' => 150]],
        ]))->assertStatus(422)->assertJsonValidationErrors('manual_discounts.0.value');
        $this->assertSame(0, $order->manualDiscounts()->count());
    }

    // === Карточка заказа ===

    public function test_rubles_are_taken_from_the_whole_order_not_from_each_piece(): void
    {
        $this->staff();
        $order = $this->add($this->order([[$this->product(1000), 3], [$this->product(2000), 1]]), 'fixed', 500);

        $this->assertEqualsWithDelta(4500, (float) $order->total_amount, 0.02);
        $this->assertEqualsWithDelta(500, (float) $order->manualDiscounts->first()->applied_amount, 0.02);
    }

    public function test_discount_larger_than_the_order_makes_it_free_and_not_negative(): void
    {
        $this->staff();
        $order = $this->add($this->order([[$this->product(1000), 1]]), 'fixed', 5000);

        $this->assertSame(0.0, (float) $order->total_amount);
        $this->assertSame(1000.0, (float) $order->manualDiscounts->first()->applied_amount);
    }

    public function test_adding_and_removing_returns_every_price_including_a_manager_price(): void
    {
        $this->staff();
        $order = $this->order([[$this->product(1000, 100), 1], [$this->product(2000), 2]]);
        $order->items()->first()->update(['price' => 777]); // ручная цена менеджера, не из каталога
        $order->updateTotalAmount();
        $before = $this->rows($order);

        $order = $this->add($order, 'percentage', 15);
        $this->assertSame(round(4777 * 0.85, 2), (float) $order->total_amount);

        $this->deleteJson("/api/orders/{$order->id}/manual-discounts/{$order->manualDiscounts->first()->id}")->assertOk();
        $order->refresh();
        $this->assertSame($before, $this->rows($order));
        $this->assertSame([4777.0, 0.0, 0.0], [(float) $order->total_amount, (float) $order->total_items_discount, (float) $order->discount_amount]);
        $this->assertSame(0, $order->manualDiscounts()->count());
    }

    public function test_a_discount_of_another_order_cannot_be_removed(): void
    {
        $this->staff();
        $one = $this->add($this->order([[$this->product(1000), 1]]), 'fixed', 100);
        $two = $this->order([[$this->product(1000), 1]]);

        $this->deleteJson("/api/orders/{$two->id}/manual-discounts/{$one->manualDiscounts->first()->id}")->assertStatus(404);
        $this->assertSame(900.0, (float) $one->fresh()->total_amount);
    }

    public function test_shipped_order_is_closed_for_discounts(): void
    {
        $this->staff();
        $order = $this->add($this->order([[$this->product(1000), 1]]), 'fixed', 100);
        $order->update(['status' => OrderStatus::SHIPPED]);

        $this->postJson("/api/orders/{$order->id}/manual-discounts", ['name' => 'А', 'type' => 'fixed', 'value' => 10])->assertStatus(422);
        $this->deleteJson("/api/orders/{$order->id}/manual-discounts/{$order->manualDiscounts->first()->id}")->assertStatus(422);
        $this->assertSame(900.0, (float) $order->fresh()->total_amount);
    }

    // === Правка состава ===

    public function test_discount_stays_and_is_recounted_when_items_are_added_and_removed(): void
    {
        $this->staff();
        foreach ([['percentage', 10, 900.0, 2700.0, 1800.0], ['fixed', 300, 700.0, 2700.0, 1700.0]] as [$type, $value, $one, $both, $second]) {
            $a = $this->product(1000);
            $b = $this->product(2000);
            $order = $this->add($this->order([[$a, 1]]), $type, $value);
            $this->assertSame($one, (float) $order->total_amount, $type);

            $order = $this->save($order, [...$this->rows($order), ['product_id' => $b->id, 'quantity' => 1, 'price' => 2000]]);
            $this->assertSame($both, (float) $order->total_amount, $type.': добавили товар');

            $order = $this->save($order, array_values(array_filter($this->rows($order), fn ($row) => $row['product_id'] === $b->id)));
            $this->assertSame($second, (float) $order->total_amount, $type.': удалили товар');
            $this->assertSame(2000.0 - $second, (float) $order->total_items_discount, $type);
            $this->assertSame(1, $order->manualDiscounts()->count(), $type);
        }
    }

    public function test_saving_without_changes_keeps_the_prices(): void
    {
        $this->staff();
        $order = $this->add($this->order([[$this->product(999.99), 3], [$this->product(1234.5), 1]]), 'fixed', 333.33);
        $before = [$this->rows($order), (float) $order->total_amount, (float) $order->discount_amount];

        $order = $this->save($order, $this->rows($order));
        $order = $this->save($order, $this->rows($order));
        $this->assertSame($before, [$this->rows($order), (float) $order->total_amount, (float) $order->discount_amount]);
    }

    public function test_price_edited_in_the_card_is_the_price_before_the_discount(): void
    {
        $this->staff();
        $order = $this->add($this->order([[$this->product(1000), 1]]), 'percentage', 10);
        $row = ['price_before_manual_discount' => true] + $this->rows($order)[0];

        // Карточка показывает 1000, менеджер ничего не менял.
        $order = $this->save($order, [['price' => 1000] + $row]);
        $this->assertSame([900.0, 100.0], [(float) $order->total_amount, (float) $order->discount_amount]);

        // Менеджер поставил 900 (совпало с ценой после скидки): это новая цена до скидки.
        $order = $this->save($order, [['price' => 900] + $row]);
        $this->assertSame([810.0, 90.0], [(float) $order->total_amount, (float) $order->discount_amount]);
    }

    public function test_gift_gets_no_share_of_the_discount(): void
    {
        $this->staff();
        $order = $this->order([[$this->product(1000), 1]]);
        $order->items()->create(['product_id' => $this->product(500)->id, 'quantity' => 1, 'price' => 0, 'discount' => 0, 'is_gift' => true]);
        $order = $this->add($order, 'fixed', 100);

        $gift = $order->items()->where('is_gift', true)->first();
        $this->assertSame([0.0, 0.0, 0.0], [(float) $gift->price, (float) $gift->discount, (float) $gift->manual_discount]);
        $this->assertSame(900.0, (float) $order->total_amount);
    }

    // === Вместе с другими скидками ===

    public function test_promo_code_amount_does_not_depend_on_the_manual_discount(): void
    {
        $this->staff();
        foreach ([PromoCode::DISCOUNT_BEHAVIOR_STACK, 'replace', 'skip'] as $behavior) {
            $order = $this->order([[$this->product(1000), 1]], ['client_id' => Client::factory()->create()->id]);
            $order = $this->add($order, 'percentage', 20);

            $code = $this->promo($behavior)->code;
            $this->assertTrue(app(OrderUpdateService::class)->update($order->fresh(), ['promo_code' => $code]));
            $order->refresh();
            // 1000 − 10% промокод = 900, затем 20% разовой скидки = 180.
            $this->assertSame([720.0, 100.0, 180.0], [(float) $order->total_amount, (float) $order->total_promo_discount, (float) $order->total_items_discount], $behavior);

            $order = $this->save($order, [...$this->rows($order), ['product_id' => $this->product(2000)->id, 'quantity' => 1, 'price' => 2000]]);
            $this->assertSame([2160.0, 300.0, 540.0], [(float) $order->total_amount, (float) $order->total_promo_discount, (float) $order->total_items_discount], $behavior.': добавили товар');

            $this->assertTrue(app(OrderUpdateService::class)->update($order->fresh(), ['promo_code' => null]));
            $order->refresh();
            $this->assertSame([2400.0, 0.0, 600.0], [(float) $order->total_amount, (float) $order->total_promo_discount, (float) $order->total_items_discount], $behavior.': сняли промокод');
        }
    }

    public function test_auto_discount_summary_does_not_take_the_manual_discount_as_its_own(): void
    {
        $this->staff();
        // Товар проведён по полной цене: автоскидка каталога к строке не применена.
        $order = $this->add($this->order([[$this->product(1000, 100), 1]]), 'percentage', 20);

        $summary = app(OrderDiscountService::class)->getAutoDiscountsSummary($order);
        $this->assertSame(0.0, $summary[0]['applied_amount']);
    }

    // === Только в своём заказе ===

    public function test_copy_of_the_order_has_no_manual_discount(): void
    {
        $this->staff();
        $order = $this->order([[$this->product(1000), 2]], ['delivery_cost' => 300]);
        $order->updateTotalAmount();
        $order = $this->add($order, 'percentage', 10);
        $this->assertSame(2100.0, (float) $order->total_amount);

        $copy = Order::findOrFail($this->postJson("/api/orders/{$order->id}/duplicate")->assertOk()->json('order.id'));
        $this->assertSame([2300.0, 0.0, 0.0], [(float) $copy->total_amount, (float) $copy->discount_amount, (float) $copy->total_items_discount]);
        $this->assertSame(0, $copy->manualDiscounts()->count());
        $this->assertSame(1000.0, (float) $copy->items()->first()->price);
        $this->assertSame(2100.0, (float) $order->fresh()->total_amount);
    }

    public function test_discount_is_visible_only_in_the_order_card(): void
    {
        $this->staff();
        $name = 'Секретная '.uniqid();
        $discounts = Discount::withTrashed()->count();
        $order = $this->order([[$this->product(1000), 1]], ['view_token' => bin2hex(random_bytes(16))]);
        $order = $this->add($order, 'percentage', 10, $name);

        $this->assertSame($discounts, Discount::withTrashed()->count());
        $this->getJson("/api/orders/{$order->id}/view")->assertOk()
            ->assertJsonPath('order.manual_discounts.0.name', $name)
            ->assertJsonPath('order.manual_discounts.0.applied_amount', '100.00')
            ->assertJsonPath('order.items.0.manual_discount', '100.00');

        $public = $this->getJson('/api/public/orders/'.$order->view_token)->assertOk()->getContent();
        $this->assertStringNotContainsString(json_encode($name), $public);
        $this->assertStringNotContainsString('manual_discount', $public);
        $this->assertStringNotContainsString('manual_discount', $order->fresh()->load('items')->toJson());
    }

    public function test_history_tells_who_changed_the_discount(): void
    {
        $user = $this->staff();
        $order = $this->add($this->order([[$this->product(1000), 1]]), 'percentage', 12.5, 'Блогер');
        $this->deleteJson("/api/orders/{$order->id}/manual-discounts/{$order->manualDiscounts->first()->id}")->assertOk();

        $notes = $order->history()->where('description', 'like', '%«Блогер»%')->orderBy('id')->get();
        $this->assertSame(['Ручная скидка «Блогер» (−12,5%) добавлена: −125,00 ₽', 'Ручная скидка «Блогер» (−12,5%) снята'], $notes->pluck('description')->all());
        $this->assertSame([$user->id, $user->id], $notes->pluck('user_id')->map(fn ($id) => (int) $id)->all());
    }
}
