<?php

namespace Tests\Unit\Services\Order;

use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Order\OrderReceiptAmounts;
use Tests\TestCase;

class OrderReceiptAmountsTest extends TestCase
{
    /** @param array<int, array{0: float, 1: int, 2: float}> $rows цена, количество, item.discount */
    private function amounts(array $order, array $rows): array
    {
        $model = new Order;
        $model->forceFill($order);
        $model->setRelation('items', $model->newCollection(array_map(
            fn ($row, $i) => (new OrderItem)->forceFill(['id' => $i + 1, 'price' => $row[0], 'quantity' => $row[1], 'discount' => $row[2]]),
            $rows,
            array_keys($rows)
        )));

        $result = (new OrderReceiptAmounts)->forOrder($model);
        // Чек обязан сходиться: строки − скидка + доставка = итог.
        $this->assertEqualsWithDelta(
            $order['total_amount'],
            $result['subtotal'] - $result['discount'] + ($order['delivery_cost'] ?? 0),
            0.01
        );

        return $result;
    }

    public function test_site_order_shows_price_before_discount_and_discount_once(): void
    {
        $r = $this->amounts(['total_amount' => 2216.10, 'discount_amount' => 1273.90, 'total_items_discount' => 1000, 'total_promo_discount' => 273.90], [[2216.10, 1, 1273.90]]);

        $this->assertSame([1 => 3490.0], $r['prices']);
        $this->assertSame(1273.90, $r['discount']);
    }

    public function test_per_unit_discount_is_multiplied_by_quantity_and_gift_stays_free(): void
    {
        $r = $this->amounts(['total_amount' => 5180, 'delivery_cost' => 200, 'discount_amount' => 2000], [[2490, 2, 1000], [0, 1, 0]]);

        $this->assertSame([1 => 3490.0, 2 => 0.0], $r['prices']);
        $this->assertSame(2000.0, $r['discount']);
    }

    public function test_insales_order_keeps_full_prices(): void
    {
        $r = $this->amounts(['total_amount' => 4482, 'discount_amount' => 2988], [[2490, 1, 0], [2490, 1, 0], [2490, 1, 0]]);

        $this->assertSame(7470.0, $r['subtotal']);
        $this->assertSame(2988.0, $r['discount']);
    }

    public function test_discount_recorded_for_the_whole_line(): void
    {
        $r = $this->amounts(['total_amount' => 7470, 'discount_amount' => 3000], [[2490, 2, 2000], [2490, 1, 1000]]);

        $this->assertSame([1 => 3490.0, 2 => 3490.0], $r['prices']);
        $this->assertSame(3000.0, $r['discount']);
    }

    public function test_discount_missing_in_items_is_not_subtracted_from_final_prices(): void
    {
        $r = $this->amounts(['total_amount' => 12780, 'discount_amount' => 1405.80], [[12780, 1, 0]]);

        $this->assertSame([1 => 12780.0], $r['prices']);
        $this->assertSame(0.0, $r['discount']);
    }

    public function test_order_without_discount(): void
    {
        $r = $this->amounts(['total_amount' => 3190, 'delivery_cost' => 200, 'discount_amount' => 0], [[2990, 1, 0]]);

        $this->assertSame([1 => 2990.0], $r['prices']);
        $this->assertSame(0.0, $r['discount']);
    }
}
