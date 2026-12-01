<?php

namespace Tests\Feature\MoySklad;

use App\Models\DeliveryServiceSetting;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\MoySklad\DemandService;
use App\Services\MoySklad\OrderService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Log;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Подарок с тем же товаром, что и в заказе, уходит в МойСклад одной строкой (иначе сканер при отгрузке
 * не принимает заказ). На сайте подарок остаётся отдельной строкой заказа.
 */
class MergedPositionsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        DeliveryServiceSetting::query()->updateOrCreate(['service_name' => 'moysklad'], ['token' => 'test-token']);
    }

    private function variant(string $name): ProductVariant
    {
        $product = Product::create([
            'name' => $name,
            'slug' => 'merge-'.uniqid(),
            'uuid' => fake()->uuid(),
            'price' => 100,
            'currency' => 'RUB',
            'is_active' => true,
            'has_variants' => true,
            'stock_quantity' => 10,
        ]);

        return ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'M',
            'sku' => 'merge-'.uniqid(),
            'uuid' => fake()->uuid(),
            'price' => 100,
            'type' => 'simple',
            'is_active' => true,
            'stock_quantity' => 10,
        ]);
    }

    private function order(array $lines): Order
    {
        static $counter = 0;
        $counter++;

        $order = Order::create([
            'order_number' => 'MRG-'.$counter,
            'client_id' => null,
            'status' => 'new',
            'payment_status' => 'paid',
            'total_amount' => 0,
        ]);

        foreach ($lines as [$variant, $quantity, $price, $gift]) {
            $order->items()->create([
                'product_id' => $variant->product_id,
                'product_variant_id' => $variant->id,
                'quantity' => $quantity,
                'price' => $price,
                'discount' => 0,
                'is_gift' => $gift,
            ]);
        }

        return $order->refresh()->load(['items.variant', 'items.product']);
    }

    private function positions(object $service, Order $order): array
    {
        $method = new ReflectionMethod($service, 'buildPositions');
        $method->setAccessible(true);

        return $method->invoke($service, $order);
    }

    public function test_gift_with_same_product_goes_to_moysklad_as_one_line(): void
    {
        $one = $this->variant('Товар 1');
        $two = $this->variant('Товар 2');
        $three = $this->variant('Товар 3');

        $order = $this->order([
            [$one, 1, 1000, false],
            [$two, 1, 1500, false],
            [$three, 1, 2000, false],
            [$three, 1, 0, true],
        ]);

        foreach ([new OrderService(), new DemandService()] as $service) {
            $positions = $this->positions($service, $order);

            $this->assertCount(3, $positions, get_class($service));
            $this->assertSame([1.0, 1.0, 2.0], array_column($positions, 'quantity'));
            // Сумма строки не меняется: 2000 ₽ за две штуки = 1000 ₽ за штуку.
            $this->assertSame([100000, 150000, 100000], array_column($positions, 'price'));
            $this->assertEquals(450000, array_sum(array_map(fn ($p) => $p['price'] * $p['quantity'], $positions)));
        }
    }

    public function test_order_positions_keep_reserve_of_merged_lines(): void
    {
        $item = $this->variant('Товар');
        $order = $this->order([[$item, 1, 1990, false], [$item, 1, 0, true]]);

        $positions = $this->positions(new OrderService(), $order);

        $this->assertCount(1, $positions);
        $this->assertSame(2.0, $positions[0]['quantity']);
        $this->assertSame(2.0, $positions[0]['reserve']);
        $this->assertSame(99500, $positions[0]['price']);
        $this->assertSame(0, $positions[0]['discount']);
    }

    public function test_different_products_and_variants_are_not_merged(): void
    {
        $first = $this->variant('Товар A');
        $second = $this->variant('Товар B');

        $order = $this->order([[$first, 1, 500, false], [$second, 1, 0, true]]);

        $this->assertCount(2, $this->positions(new DemandService(), $order));
    }

    public function test_paid_lines_of_one_product_with_different_prices_keep_the_total(): void
    {
        $item = $this->variant('Товар');
        $order = $this->order([[$item, 2, 1000, false], [$item, 1, 400, false]]);

        $positions = $this->positions(new DemandService(), $order);

        $this->assertCount(1, $positions);
        $this->assertSame(3.0, $positions[0]['quantity']);
        $this->assertSame(80000, $positions[0]['price']);
    }

    public function test_merging_does_not_log_incomplete_order_warning(): void
    {
        $item = $this->variant('Товар');
        $order = $this->order([[$item, 1, 1000, false], [$item, 1, 0, true]]);

        Log::spy();
        $service = new OrderService();
        $positions = $this->positions($service, $order);

        $method = new ReflectionMethod($service, 'logIncompletePositionsIfAny');
        $method->setAccessible(true);
        $method->invoke($service, $order, $positions);

        Log::shouldNotHaveReceived('warning');
    }
}
