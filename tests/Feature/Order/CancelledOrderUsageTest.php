<?php

namespace Tests\Feature\Order;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Client;
use App\Models\Order;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\PromoCodeUsage;
use App\Models\Promotion;
use App\Models\PromotionUsage;
use App\Models\User;
use App\Services\Order\OrderCreationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Отмена из карточки заказа возвращает использование промокода и акций, возврат в «Новый» занимает его снова. */
class CancelledOrderUsageTest extends TestCase
{
    use DatabaseTransactions;

    private Order $order;

    private PromoCode $code;

    private Promotion $gift;

    private Promotion $tier;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Sanctum::actingAs(User::factory()->create());

        $client = Client::factory()->create();
        $product = Product::create(['name' => 'Товар '.uniqid(), 'price' => 1000, 'is_active' => true, 'stock_quantity' => 10]);
        // В счётчике есть использования и других заказов: чужие отмена не трогает.
        $this->code = PromoCode::create([
            'code' => 'T'.strtoupper(uniqid()), 'discount_type' => 'percentage', 'discount_amount' => 10,
            'discount_behavior' => 'stack', 'is_active' => true, 'type' => 'all', 'applies_to_all_products' => true,
            'applies_to_all_clients' => true, 'customer_type' => 'all', 'times_used' => 5,
        ]);
        $this->gift = $this->promotion(Promotion::TYPE_GIFT);
        $this->tier = $this->promotion(Promotion::TYPE_TIERED_DISCOUNT);

        $this->order = Order::factory()->create([
            'client_id' => $client->id, 'status' => OrderStatus::NEW, 'payment_status' => PaymentStatus::PENDING,
            'promo_code_id' => $this->code->id, 'promotion_id' => $this->gift->id, 'total_promo_discount' => 100,
        ]);
        $this->order->items()->create(['product_id' => $product->id, 'quantity' => 3, 'price' => 900, 'discount' => 0, 'tier_promotion_id' => $this->tier->id, 'tier_discount_percent' => 10]);
        $this->order->items()->create(['product_id' => $product->id, 'quantity' => 1, 'price' => 0, 'discount' => 0, 'is_gift' => true, 'promotion_id' => $this->gift->id]);

        PromoCodeUsage::create(['promo_code_id' => $this->code->id, 'client_id' => $client->id, 'order_id' => $this->order->id, 'discount_amount' => 100]);
        PromotionUsage::create(['promotion_id' => $this->gift->id, 'order_id' => $this->order->id, 'client_id' => $client->id, 'gift_product_id' => $product->id, 'gift_quantity' => 1]);
        PromotionUsage::create(['promotion_id' => $this->tier->id, 'order_id' => $this->order->id, 'client_id' => $client->id, 'gift_quantity' => 0, 'used_discount_instead' => true]);
    }

    private function promotion(string $type): Promotion
    {
        return Promotion::create([
            'type' => $type, 'name' => 'Акция '.uniqid(), 'min_purchase_amount' => 0, 'allow_promo_codes' => true,
            'is_active' => true, 'priority' => 1, 'times_used' => 5,
        ]);
    }

    private function setStatus(string $status): void
    {
        $this->putJson('/api/orders/'.$this->order->id, ['status' => $status])->assertOk();
    }

    private function assertUsage(int $rows, int $counter): void
    {
        $id = $this->order->id;
        $this->assertSame($rows, PromoCodeUsage::where('order_id', $id)->count());
        $this->assertSame($rows * 2, PromotionUsage::where('order_id', $id)->count());
        $this->assertSame([$counter, $counter, $counter], [
            $this->code->fresh()->times_used, $this->gift->fresh()->times_used, $this->tier->fresh()->times_used,
        ]);
    }

    public function test_cancel_from_the_order_card_releases_usage_and_keeps_the_order(): void
    {
        $total = $this->order->fresh()->total_amount;
        $this->setStatus('cancelled');

        $this->assertUsage(0, 4);
        $order = $this->order->fresh();
        $this->assertSame($this->code->id, $order->promo_code_id);
        $this->assertSame($this->gift->id, $order->promotion_id);
        $this->assertSame(2, $order->items()->count());
        $this->assertEquals($total, $order->total_amount);
    }

    public function test_reopening_takes_the_usage_again(): void
    {
        $this->setStatus('cancelled');
        $this->setStatus('new');
        $this->assertUsage(1, 5);

        $gift = PromotionUsage::where('order_id', $this->order->id)->where('promotion_id', $this->gift->id)->first();
        $this->assertSame(1, $gift->gift_quantity);
        $this->assertFalse($gift->used_discount_instead);

        $this->setStatus('cancelled');
        $this->assertUsage(0, 4);
    }

    public function test_auto_cancel_keeps_the_gift_for_an_order_paid_later(): void
    {
        $this->order->updateQuietly(['reservation_expires_at' => now()->subMinute()]);
        $this->artisan('orders:cancel-unpaid')->assertSuccessful();

        $order = $this->order->fresh();
        $this->assertSame(OrderStatus::CANCELLED, $order->status);
        $this->assertUsage(0, 4);
        $this->assertSame(1, $order->items()->where('is_gift', true)->where('promotion_id', $this->gift->id)->count());

        // Оплата пришла после автоотмены, менеджер вернул заказ в «Новый».
        $order->updateQuietly(['payment_status' => PaymentStatus::PAID]);
        $this->setStatus('new');
        $this->assertUsage(1, 5);
        $this->assertSame(1, $order->items()->where('is_gift', true)->count());
    }

    public function test_second_cancel_does_not_release_twice(): void
    {
        $this->setStatus('cancelled');
        app(OrderCreationService::class)->cancelOrder($this->order->fresh(), 'повторно');
        $this->assertUsage(0, 4);
    }

    public function test_reopening_an_order_cancelled_before_the_fix_does_not_count_it_twice(): void
    {
        $this->order->updateQuietly(['status' => OrderStatus::CANCELLED]);
        $this->setStatus('new');
        $this->assertUsage(1, 5);
    }

    public function test_other_status_changes_do_not_touch_usage(): void
    {
        $this->setStatus('processing');
        $this->assertUsage(1, 5);
    }

    public function test_a_copied_order_holds_the_promo_code_itself(): void
    {
        $copyId = $this->postJson('/api/orders/'.$this->order->id.'/duplicate')->assertOk()->json('order.id');

        $usage = PromoCodeUsage::where('order_id', $copyId)->sole();
        $this->assertSame($this->code->id, (int) $usage->promo_code_id);
        $this->assertSame((int) $this->order->client_id, (int) $usage->client_id);
        $this->assertEquals(100, (float) $usage->discount_amount);
        $this->assertSame(6, (int) $this->code->fresh()->times_used);

        // Исходный заказ отменили: скидка осталась в копии, код по-прежнему использован.
        $this->setStatus('cancelled');
        $this->assertSame([$copyId], $this->code->usages()->pluck('order_id')->all());
        $this->assertSame(5, (int) $this->code->fresh()->times_used);

        // Отменили и копию — код снова свободен.
        $this->putJson('/api/orders/'.$copyId, ['status' => 'cancelled'])->assertOk();
        $this->assertSame(0, $this->code->usages()->count());
        $this->assertSame(4, (int) $this->code->fresh()->times_used);
    }

    public function test_a_copy_of_an_order_without_a_promo_code_records_nothing(): void
    {
        $this->order->update(['promo_code_id' => null, 'total_promo_discount' => 0]);

        $copyId = $this->postJson('/api/orders/'.$this->order->id.'/duplicate')->assertOk()->json('order.id');

        $this->assertSame(0, PromoCodeUsage::where('order_id', $copyId)->count());
        $this->assertSame(5, (int) $this->code->fresh()->times_used);
    }
}
