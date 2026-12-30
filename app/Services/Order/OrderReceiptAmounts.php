<?php

namespace App\Services\Order;

use App\Models\Order;

/**
 * Суммы для товарного чека (печать) и письма «Заказ №…».
 *
 * Чек вычитает скидку из суммы строк, поэтому в строках нужны цены до скидки:
 * сумма строк − скидка + доставка = итог. В заказе цены записаны по-разному:
 *  - InSales: price до скидки, скидка только в заказе;
 *  - сайт: price после скидки, в item.discount скидка за штуку;
 *  - часть заказов до 22.12.2026: в item.discount скидка за всю строку.
 */
class OrderReceiptAmounts
{
    private const TOLERANCE = 1.0;

    /**
     * prices — цена за штуку до скидки, ключ — id позиции.
     *
     * @return array{prices: array<int, float>, subtotal: float, discount: float}
     */
    public function forOrder(Order $order): array
    {
        $items = $order->items;
        // discount_amount уже = total_items_discount + total_promo_discount.
        $orderDiscount = (float) $order->discount_amount;

        $net = $items->sum(fn ($i) => (float) $i->price * (int) $i->quantity);
        $perUnit = $items->sum(fn ($i) => (float) $i->discount * (int) $i->quantity);
        $perLine = $items->sum(fn ($i) => (float) $i->discount);

        $paidForItems = (float) $order->total_amount
            - (float) $order->delivery_cost
            + (float) $order->gift_card_amount
            + (float) $order->bonuses_used;

        $pricesBeforeDiscount = $orderDiscount > 0
            && abs($net - $orderDiscount - $paidForItems) <= self::TOLERANCE;

        if ($pricesBeforeDiscount) {
            $lineDiscount = fn ($i) => 0.0;
            $discount = $orderDiscount;
        } elseif ($perUnit > $orderDiscount + self::TOLERANCE && abs($perLine - $orderDiscount) <= self::TOLERANCE) {
            $lineDiscount = fn ($i) => (float) $i->discount;
            $discount = $perLine;
        } else {
            // Скидка, которой нет в позициях, уже сидит в price: цену до неё
            // не восстановить, поэтому в чеке её отдельно не показываем.
            $lineDiscount = fn ($i) => (float) $i->discount * (int) $i->quantity;
            $discount = $perUnit;
        }

        $prices = [];
        foreach ($items as $item) {
            $quantity = (int) $item->quantity;
            $prices[$item->id] = round(
                (float) $item->price + ($quantity > 0 ? $lineDiscount($item) / $quantity : 0),
                2
            );
        }

        return [
            'prices' => $prices,
            'subtotal' => round($net + $items->sum($lineDiscount), 2),
            'discount' => round($discount, 2),
        ];
    }
}
