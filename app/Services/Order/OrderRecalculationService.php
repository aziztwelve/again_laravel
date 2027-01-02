<?php

namespace App\Services\Order;

use App\Models\Order;

/**
 * Единая точка пересчёта заказа после правки состава (docs/tasks/order-edit-scenarios.md, п. 3.1).
 *
 * Порядок: скидки и промокод на новые позиции → снятие ручных скидок, которым не к чему применяться →
 * пересборка сводных скидок по строкам → итог. Бесплатную доставку после этого пересчитывает
 * OrderUpdateService (по отпечатку состава), выгрузку в МойСклад ставит он же.
 *
 * Цены позиций, которые уже были в заказе, не меняются (решение Q3): ни ручная цена менеджера,
 * ни цена закончившейся акции. Деньги сервис не двигает (решение Q1): разницу по оплате только
 * считает OrderPaymentBalance и записывает в историю.
 */
class OrderRecalculationService
{
    public function __construct(
        protected OrderDiscountService $discountService,
        protected OrderHistoryService $historyService,
        protected OrderPaymentBalance $paymentBalance,
        protected OrderManualDiscountService $oneOffDiscountService,
    ) {}

    /**
     * @param  int[]  $newItemIds  позиции, добавленные этой правкой по каталожной цене
     */
    public function afterItemsEdit(Order $order, array $newItemIds = []): void
    {
        $order->refresh();
        // Разовые скидки снимаем с прежних строк и в конце раскладываем заново по новому составу.
        $this->oneOffDiscountService->strip($order);

        $this->discountService->applyAttachedDiscountsToItems($order, $newItemIds);

        foreach ($this->discountService->detachInapplicableManualDiscounts($order) as $name) {
            $this->historyService->logNote($order, "Скидка «{$name}» снята: в заказе не осталось подходящих товаров");
        }

        $this->discountService->rebuildSummary($order->refresh());

        $order->refresh();
        if ($order->promo_code_id) {
            // Как при привязке промокода: сумма до скидок = итог позиций + скидки.
            $order->total_amount_original = round(
                (float) $order->items()->where('is_gift', false)->get()
                    ->sum(fn ($item) => (int) $item->quantity * ((float) $item->price + (float) ($item->discount ?? 0))),
                2
            );
            $order->save();
        }

        $this->oneOffDiscountService->apply($order);
        $order->updateTotalAmount();
    }

    /**
     * Записать в историю разницу по оплате после правки заказа: «к доплате» или «к возврату».
     * Пишет только если итог изменился и расчёты не сошлись; ничего не списывает и не возвращает.
     */
    public function logBalanceChange(Order $order, float $totalBefore): void
    {
        $order->refresh();
        $totalAfter = round((float) $order->total_amount, 2);
        if (abs($totalAfter - round($totalBefore, 2)) < 0.005) {
            return;
        }

        $balance = $this->paymentBalance->forOrder($order);
        if (! in_array($balance['state'], ['to_pay', 'to_refund'], true)) {
            return;
        }

        $money = fn (float $value) => number_format($value, 2, ',', ' ').' ₽';
        $tail = $balance['state'] === 'to_pay'
            ? 'К доплате '.$money((float) $balance['balance'])
            : 'К возврату '.$money(-(float) $balance['balance']);

        $this->historyService->logNote(
            $order,
            'Сумма заказа изменена с '.$money($totalBefore).' на '.$money($totalAfter)
                .'. Оплачено '.$money($balance['net_paid']).'. '.$tail
        );
    }
}
