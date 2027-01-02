<?php

namespace Tests\Feature\Order;

use App\Jobs\SyncOrderToMoySkladJob;
use App\Models\Client;
use App\Models\Discount;
use App\Models\FreeShippingRule;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Services\Delivery\FreeShippingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Готовая скидка из списка (кнопка «Скидка» в карточке и в новом заказе): бесплатная доставка, история и МойСклад
 * пересчитываются так же, как при любой другой правке заказа (docs/tasks/order-edit-scenarios.md, сценарий №7).
 */
class OrderListDiscountTest extends TestCase
{
    use DatabaseTransactions;

    private Product $product;

    private Discount $discount;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        Sanctum::actingAs(User::factory()->create());

        FreeShippingRule::query()->update(['is_active' => false]);
        FreeShippingRule::create(['name' => 'LD rule', 'is_active' => true, 'priority' => 0, 'min_order_amount' => 5000]);
        app(FreeShippingService::class)->flushCache();

        $this->product = Product::create([
            'name' => 'LD test '.uniqid(), 'slug' => 'ld-test-'.uniqid(), 'price' => 5200,
            'currency' => 'RUB', 'is_active' => true, 'has_variants' => false, 'stock_quantity' => 100,
        ]);
        // Скрытая скидка сама не ставится, её добавляет менеджер.
        $this->discount = Discount::create([
            'name' => 'LD '.uniqid(), 'type' => 'fixed', 'value' => 600, 'is_active' => true,
            'customer_type' => Discount::CUSTOMER_TYPE_HIDDEN, 'discount_type' => 'specific',
        ]);
        $this->discount->products()->attach($this->product->id);
    }

    /** Заказ на 5 200 ₽ с бесплатной доставкой (тариф 500 ₽). */
    private function order(array $attrs = []): Order
    {
        $order = Order::create($attrs + [
            'order_number' => 'LD-'.uniqid(), 'status' => 'new', 'payment_status' => 'pending',
            'delivery_cost' => 500, 'total_amount' => 0, 'created_at' => now(),
        ]);
        $order->items()->create(['product_id' => $this->product->id, 'quantity' => 1, 'price' => 5200, 'discount' => 0]);
        app(FreeShippingService::class)->applyToOrder($order);

        return $order->fresh();
    }

    private function apply(Order $order)
    {
        return $this->postJson("/api/orders/{$order->id}/apply-discount", ['discount_id' => $this->discount->id]);
    }

    private function assertMoney(Order $order, float $items, float $delivery, ?float $tariff): void
    {
        $order = $order->fresh();
        $this->assertSame($items, (float) $order->items()->sum('price'), 'товары');
        $this->assertSame($delivery, (float) $order->delivery_cost, 'доставка');
        $this->assertSame($tariff, $order->delivery_cost_original === null ? null : (float) $order->delivery_cost_original, 'тариф');
        $this->assertSame($items + $delivery, (float) $order->total_amount, 'итог');
    }

    public function test_delivery_becomes_paid_when_the_discount_drops_the_amount_below_the_threshold(): void
    {
        $order = $this->order();
        $this->assertMoney($order, 5200, 0, 500);

        $this->apply($order)->assertOk()->assertJsonPath('success', true)
            ->assertJsonPath('message', "Скидка «{$this->discount->name}» применена");

        $this->assertMoney($order, 4600, 500, null);
        $this->assertSame(600.0, (float) $order->fresh()->total_items_discount);
    }

    public function test_delivery_is_free_again_after_the_discount_is_removed(): void
    {
        $order = $this->order();
        $this->apply($order)->assertOk();
        $this->deleteJson("/api/orders/{$order->id}/discount", ['discount_id' => $this->discount->id])
            ->assertOk()->assertJsonPath('message', 'Скидка снята');
        $this->assertMoney($order, 5200, 0, 500);
        $this->assertSame(0, $order->appliedDiscounts()->count());

        $this->apply($order)->assertOk();
        $this->assertMoney($order, 4600, 500, null);
        $this->deleteJson("/api/orders/{$order->id}/discount")->assertOk()->assertJsonPath('message', 'Все скидки сняты');
        $this->assertMoney($order, 5200, 0, 500);
        $this->assertSame(0, $order->appliedDiscounts()->count());
    }

    public function test_delivery_stays_free_when_the_amount_is_still_above_the_threshold(): void
    {
        $this->discount->update(['value' => 100]);
        $order = $this->order();
        $this->apply($order)->assertOk();
        $this->assertMoney($order, 5100, 0, 500);
    }

    public function test_paid_delivery_set_by_the_manager_is_kept(): void
    {
        $order = $this->order(['delivery_cost' => 900, 'delivery_cost_manual' => true]);
        $this->assertMoney($order, 5200, 900, null);
        $this->apply($order)->assertOk();
        $this->assertMoney($order, 4600, 900, null);
        $this->deleteJson("/api/orders/{$order->id}/discount")->assertOk();
        $this->assertMoney($order, 5200, 900, null);
    }

    public function test_new_order_gets_paid_delivery_when_the_discount_is_applied_right_after_creation(): void
    {
        $person = ['first_name' => 'Анна', 'last_name' => 'Тестова', 'phone' => '+79990000000'];
        $id = $this->postJson('/api/orders', [
            'client_id' => Client::factory()->create()->id, 'user' => $person, 'recipient' => $person,
            'delivery_address' => ['country' => 'Россия', 'city' => 'Москва', 'address' => 'Тестовая, 1'],
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'price' => 5200]],
            'delivery_data' => ['price' => 300],
            'status' => 'new', 'payment_status' => 'pending', 'payment_method' => 'card',
        ])->assertStatus(201)->json('order.id');
        $order = Order::findOrFail($id);
        $this->assertSame(0.0, (float) $order->delivery_cost);
        $tariff = (float) $order->delivery_cost_original;

        $this->apply($order)->assertOk();
        $this->assertMoney($order, 4600, $tariff, null);
    }

    public function test_refusals_change_nothing(): void
    {
        $order = $this->order();
        $this->deleteJson("/api/orders/{$order->id}/discount", ['discount_id' => $this->discount->id])->assertStatus(404);

        $this->apply($order)->assertOk();
        $this->apply($order)->assertStatus(409);
        // Непонятный номер скидки не должен снять все скидки заказа.
        $this->deleteJson("/api/orders/{$order->id}/discount", ['discount_id' => 'abc'])->assertStatus(404);
        $this->assertSame(1, $order->appliedDiscounts()->count());
        $this->assertMoney($order, 4600, 500, null);

        $shipped = $this->order();
        $shipped->forceFill(['status' => 'shipped'])->saveQuietly();
        $this->apply($shipped)->assertStatus(422);
        $this->deleteJson("/api/orders/{$shipped->id}/discount")->assertStatus(422);
        $this->assertMoney($shipped, 5200, 0, 500);
    }

    public function test_history_of_a_paid_order_has_one_line_per_change(): void
    {
        $order = $this->order(['payment_status' => 'paid', 'paid_at' => now()]);
        Payment::create(['order_id' => $order->id, 'provider' => 'cloudpayment', 'amount' => 5200, 'currency' => 'RUB', 'status' => Payment::STATUS_COMPLETED]);

        $this->apply($order)->assertOk();

        $lines = $order->history()->pluck('description');
        $count = fn (string $start) => $lines->filter(fn ($line) => str_starts_with($line, $start))->count();
        $this->assertSame(1, $count('Стоимость доставки изменён с'), $lines->implode(' | '));
        $this->assertSame(1, $count('Сумма заказа изменён с'), $lines->implode(' | '));
        $this->assertSame(1, $count('Сумма заказа изменена с'), $lines->implode(' | '));
        $this->assertStringContainsString('К возврату 100,00', $lines->first(fn ($line) => str_starts_with($line, 'Сумма заказа изменена с')));
    }

    public function test_order_already_in_moysklad_is_exported_again_once_per_change(): void
    {
        $order = $this->order(['moysklad_order_uuid' => 'ms-'.uniqid()]);
        $this->apply($order)->assertOk();
        Queue::assertPushed(SyncOrderToMoySkladJob::class, 1);

        $other = $this->order();
        $this->apply($other)->assertOk();
        Queue::assertPushed(SyncOrderToMoySkladJob::class, 1);
    }
}
