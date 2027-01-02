<?php

namespace App\Services\Order;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderManualDiscount;
use App\Support\FixedDiscountAllocator;

/**
 * Разовые ручные скидки заказа — последний слой цены, поверх автоскидок, акций, скидок из списка и промокода.
 *
 * Процент берётся от цены позиции после остальных скидок, сумма в рублях — со всего заказа (делится между
 * позициями пропорционально их стоимости). Доля слоя в цене штуки хранится в order_items.manual_discount,
 * поэтому слой можно снять (strip), пересчитать остальное обычным путём и положить обратно (apply):
 * при удалении и добавлении товаров скидка остаётся и считается по новому составу.
 */
class OrderManualDiscountService
{
    public function __construct(protected OrderHistoryService $historyService) {}

    /**
     * Добавить скидки в заказ и пересчитать его.
     *
     * @param  array<int, array{name: string, type: string, value: float|int|string}>  $discounts
     */
    public function add(Order $order, array $discounts, ?int $userId = null): void
    {
        if ($discounts === []) {
            return;
        }

        $this->strip($order);

        $position = (int) $order->manualDiscounts()->max('position');
        $created = [];
        foreach ($discounts as $discount) {
            $created[] = $order->manualDiscounts()->create([
                'name' => trim((string) $discount['name']),
                'type' => $discount['type'],
                'value' => round((float) $discount['value'], 2),
                'position' => ++$position,
                'created_by' => $userId,
            ]);
        }

        $this->apply($order);
        $order->updateTotalAmount();

        foreach ($created as $discount) {
            $this->historyService->logNote(
                $order,
                "Ручная скидка «{$discount->name}» ({$discount->valueLabel()}) добавлена: −".$this->money((float) $discount->refresh()->applied_amount)
            );
        }
    }

    /** Снять скидку этого заказа. false — такой скидки у заказа нет. */
    public function remove(Order $order, int $discountId): bool
    {
        $discount = $order->manualDiscounts()->whereKey($discountId)->first();
        if (! $discount) {
            return false;
        }

        $this->strip($order);
        $discount->delete();
        $this->apply($order);
        $order->updateTotalAmount();

        $this->historyService->logNote($order, "Ручная скидка «{$discount->name}» ({$discount->valueLabel()}) снята");

        return true;
    }

    /** Убрать долю разовых скидок из цен позиций и сумм заказа. Сами скидки остаются. */
    public function strip(Order $order): void
    {
        $removed = 0.0;
        foreach ($order->items()->where('manual_discount', '>', 0)->get() as $item) {
            $share = (float) $item->manual_discount;
            $item->update([
                'price' => round((float) $item->price + $share, 2),
                'discount' => max(0, round((float) $item->discount - $share, 2)),
                'manual_discount' => 0,
            ]);
            $removed += $share * (int) $item->quantity;
        }

        if ($removed > 0) {
            $this->changeTotals($order, -$removed);
        }
    }

    /**
     * Положить разовые скидки поверх текущих цен. Вызывать только после strip(), итог заказа
     * (updateTotalAmount) пересчитывает вызывающий.
     */
    public function apply(Order $order): void
    {
        $discounts = $order->manualDiscounts()->get();
        if ($discounts->isEmpty()) {
            return;
        }

        $items = $order->items()->where('is_gift', false)->where('price', '>', 0)->get()->keyBy('id');
        $prices = $items->map(fn (OrderItem $item) => (float) $item->price)->all();
        $added = 0.0;

        foreach ($discounts as $discount) {
            $shares = $this->shares($discount, $items, $prices);
            $amount = 0.0;
            foreach ($shares as $id => $share) {
                $prices[$id] = round($prices[$id] - $share, 2);
                $amount += $share * (int) $items[$id]->quantity;
            }
            $discount->update(['applied_amount' => round($amount, 2)]);
            $added += $amount;
        }

        foreach ($items as $id => $item) {
            $share = round((float) $item->price - $prices[$id], 2);
            if ($share <= 0) {
                continue;
            }
            $item->update([
                'price' => $prices[$id],
                'discount' => round((float) $item->discount + $share, 2),
                'manual_discount' => $share,
            ]);
        }

        $this->changeTotals($order, $added);
    }

    /**
     * Скидка на одну штуку по каждой позиции.
     *
     * @param  \Illuminate\Support\Collection<int, OrderItem>  $items
     * @param  array<int, float>  $prices  цены с учётом предыдущих разовых скидок
     * @return array<int, float>
     */
    private function shares(OrderManualDiscount $discount, $items, array $prices): array
    {
        if ($discount->type === OrderManualDiscount::TYPE_PERCENTAGE) {
            $percent = min(100.0, (float) $discount->value);

            return array_map(fn (float $price) => round($price * $percent / 100, 2), $prices);
        }

        $lines = [];
        foreach ($prices as $id => $price) {
            $lines[$id] = ['base_unit' => $price, 'quantity' => (int) $items[$id]->quantity];
        }

        return FixedDiscountAllocator::allocate((float) $discount->value, $lines);
    }

    private function changeTotals(Order $order, float $delta): void
    {
        $order->total_items_discount = max(0, round((float) $order->total_items_discount + $delta, 2));
        $order->discount_amount = max(0, round((float) $order->discount_amount + $delta, 2));
        $order->save();
    }

    private function money(float $value): string
    {
        return number_format($value, 2, ',', ' ').' ₽';
    }
}
