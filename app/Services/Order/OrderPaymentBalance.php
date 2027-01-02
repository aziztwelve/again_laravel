<?php

namespace App\Services\Order;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRefund;

/**
 * Расчёты по заказу: сколько оплачено, сколько вернули, сколько осталось доплатить или вернуть.
 *
 * Деньги здесь не двигаются никогда: сервис только считает. Доплату и возврат выполняет менеджер
 * кнопкой (решение Q1 в docs/tasks/order-edit-scenarios.md).
 *
 * Оплаченное считается по платежам платёжных систем (таблица `payments`): завершённые и возвращённые
 * минус записи возврата. Если у заказа нет ни одного такого платежа, а статус оплаты «Оплачен», заказ
 * оплачен вне системы (импорт из InSales, оплата отмечена вручную): считаем его оплаченным на всю сумму,
 * долга и возврата нет. Иначе у 30 тыс. старых заказов появился бы «долг на всю сумму».
 */
class OrderPaymentBalance
{
    /** Разница меньше копейки считается нулём. */
    private const EPSILON = 0.005;

    /**
     * @return array{
     *     total: float,
     *     paid: float,
     *     refunded: float,
     *     compensated: float,
     *     net_paid: float,
     *     balance: float|null,
     *     state: string,
     *     outside_system: bool,
     *     refund_pending: float,
     *     refund_declined: array|null
     * }
     *   «Возвращено» — только подтверждённые возвраты. refund_pending — отправлено в банк и ещё не подтверждено,
     *   refund_declined — последний отказ банка, который ещё не перекрыт новой попыткой.
     *   balance > 0 — клиенту доплатить, balance < 0 — клиенту вернуть, 0 — расчёты сошлись, null — оплаты не было.
     *   state: none | settled | to_pay | to_refund.
     */
    public function forOrder(Order $order): array
    {
        $total = round((float) $order->total_amount, 2);

        $payments = Payment::query()
            ->where('order_id', $order->id)
            ->whereIn('status', [Payment::STATUS_COMPLETED, Payment::STATUS_REFUNDED])
            ->get(['id', 'amount', 'status']);

        $outside = false;
        $pending = 0.0;
        $declined = null;
        if ($payments->isEmpty()) {
            if ($order->payment_status !== PaymentStatus::PAID) {
                return $this->result($total, 0.0, 0.0, null, false, 0.0);
            }
            // Оплачен вне системы: платежей нет, считаем оплаченным на всю сумму. Заказ, целиком оплаченный
            // сертификатом, денег не приносил: total_amount у него уже без сертификата, и если менеджер
            // добавит товар, весь остаток — долг клиента.
            $outside = $order->payment_id !== Order::PAID_BY_GIFT_CARD;
            $paid = $outside ? $total : 0.0;
            $refunded = 0.0;
            $compensated = 0.0;
        } else {
            $paid = round((float) $payments->sum('amount'), 2);
            // В «Расчёты» идут только подтверждённые возвраты: ответ «принято» от банка деньгами ещё не является.
            $rows = PaymentRefund::query()
                ->whereIn('payment_id', $payments->pluck('id'))
                ->where('status', PaymentRefund::STATUS_COMPLETED)
                ->selectRaw('payment_id, kind, SUM(amount) as total')
                ->groupBy('payment_id', 'kind')
                ->get();
            $byPayment = fn (int $paymentId, string $kind) => (float) $rows
                ->where('payment_id', $paymentId)->where('kind', $kind)->sum('total');

            $refunded = 0.0;
            $compensated = 0.0;
            foreach ($payments as $payment) {
                $amount = (float) $payment->amount;
                // Компенсация не больше суммы платежа: повтор уведомления провайдера не должен её удваивать.
                $comp = min($byPayment($payment->id, PaymentRefund::KIND_COMPENSATION), $amount);
                // Платёж «Возвращён» вернулся целиком, даже если записи возврата нет (так помечали до учёта частичных).
                $back = $payment->status === Payment::STATUS_REFUNDED
                    ? $amount - $comp
                    : min($byPayment($payment->id, PaymentRefund::KIND_BALANCE), $amount - $comp);
                $refunded += $back;
                $compensated += $comp;
            }
            $refunded = round($refunded, 2);
            $compensated = round($compensated, 2);
            $pending = round((float) PaymentRefund::query()
                ->whereIn('payment_id', $payments->pluck('id'))
                ->where('status', PaymentRefund::STATUS_PENDING)
                ->sum('amount'), 2);
            $declined = $this->lastDeclined($payments);
        }

        // Отменённый и возвращённый заказ: итог уже не про клиента, «к доплате» тут было бы ложным.
        if ($this->isClosedWithRefund($order)) {
            return $this->result($total, $paid, $refunded, null, $outside, $compensated, $pending, $declined);
        }

        // Компенсация клиенту в расчёт долга не входит: сумма заказа осталась прежней, клиент ничего не должен.
        $balance = round($total - ($paid - $refunded), 2);
        if (abs($balance) < self::EPSILON) {
            $balance = 0.0;
        }

        return $this->result($total, $paid, $refunded, $balance, $outside, $compensated, $pending, $declined);
    }

    /**
     * Последний отказ банка по возврату, после которого новой попытки не было. По нему менеджер видит,
     * что деньги клиенту не вернулись; retry_available — платёж снова можно возвращать.
     *
     * @param  \Illuminate\Support\Collection<int, Payment>  $payments
     * @return array{amount: float, reason: ?string, at: ?string, payment_id: int, retry_available: bool}|null
     */
    private function lastDeclined($payments): ?array
    {
        $declined = PaymentRefund::query()
            ->whereIn('payment_id', $payments->pluck('id'))
            ->where('status', PaymentRefund::STATUS_DECLINED)
            ->orderByDesc('id')
            ->get()
            ->first(fn (PaymentRefund $row) => ! PaymentRefund::query()
                ->where('payment_id', $row->payment_id)
                ->where('id', '>', $row->id)
                ->whereIn('status', [PaymentRefund::STATUS_PENDING, PaymentRefund::STATUS_COMPLETED])
                ->exists());
        if (! $declined) {
            return null;
        }

        $payment = $payments->firstWhere('id', $declined->payment_id);

        return [
            'amount' => round((float) $declined->amount, 2),
            'reason' => $declined->failure_reason,
            'at' => $declined->status_checked_at?->toIso8601String(),
            'payment_id' => (int) $declined->payment_id,
            'retry_available' => $payment && $payment->refundableAmount() > 0,
        ];
    }

    /** Остаток к доплате (0, если доплачивать нечего). */
    public function amountDue(Order $order): float
    {
        $balance = $this->forOrder($order)['balance'];

        return $balance !== null && $balance > 0 ? $balance : 0.0;
    }

    /** Сколько нужно вернуть клиенту (0, если возвращать нечего). */
    public function amountToRefund(Order $order): float
    {
        $balance = $this->forOrder($order)['balance'];

        return $balance !== null && $balance < 0 ? round(-$balance, 2) : 0.0;
    }

    private function isClosedWithRefund(Order $order): bool
    {
        return $order->payment_status === PaymentStatus::REFUNDED
            || in_array($order->status, [OrderStatus::CANCELLED, OrderStatus::RETURN_PAYMENT], true);
    }

    private function result(float $total, float $paid, float $refunded, ?float $balance, bool $outside, float $compensated = 0.0, float $pending = 0.0, ?array $declined = null): array
    {
        $state = match (true) {
            $balance === null => 'none',
            $balance > 0 => 'to_pay',
            $balance < 0 => 'to_refund',
            default => 'settled',
        };

        return [
            'total' => $total,
            'paid' => $paid,
            'refunded' => $refunded,
            'compensated' => round($compensated, 2),
            'net_paid' => round($paid - $refunded - $compensated, 2),
            'balance' => $balance,
            'state' => $state,
            'outside_system' => $outside,
            'refund_pending' => round($pending, 2),
            'refund_declined' => $declined,
        ];
    }
}
