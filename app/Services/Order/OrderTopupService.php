<?php

namespace App\Services\Order;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Api\Public\Order\CloudPaymentsController;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Notifications\OrderNotificationService;
use App\Services\Payment\RobokassaService;
use App\Services\Payment\YandexPayService;
use Illuminate\Support\Facades\Log;

/**
 * Доплата по оплаченному заказу: менеджер отправляет клиенту ссылку, клиент оплачивает остаток
 * по тому же способу оплаты (docs/tasks/order-edit-scenarios.md, п. 3.4).
 *
 * Деньги сам менеджер не списывает: сервис ставит метку «ссылка отправлена» и пишет клиенту.
 * Платёж создаёт провайдер, когда клиент нажимает «Доплатить» на странице заказа; сумма — остаток по «Расчётам».
 */
class OrderTopupService
{
    public function __construct(
        protected OrderPaymentBalance $balance,
        protected OrderHistoryService $history,
        protected OrderNotificationService $notifications,
    ) {}

    /** Состояние доплаты для карточки заказа. */
    public function state(Order $order): array
    {
        $due = $this->balance->amountDue($order);

        return [
            'requested' => $order->topup_requested_at !== null,
            'requested_at' => $order->topup_requested_at?->toIso8601String(),
            'open' => $order->isTopupOpen(),
            'amount_due' => $due,
            'can_request' => $this->cannotRequestReason($order) === null,
            'blocked_reason' => $this->cannotRequestReason($order),
            'pending_payment' => Payment::query()
                ->where('order_id', $order->id)->where('kind', Payment::KIND_TOPUP)
                ->where('status', Payment::STATUS_PENDING)->where('created_at', '>=', now()->subDay())
                ->exists(),
        ];
    }

    /** Почему ссылку на доплату сейчас отправить нельзя (null — можно). */
    public function cannotRequestReason(Order $order): ?string
    {
        if ($order->payment_status !== PaymentStatus::PAID) {
            return 'Заказ не оплачен: клиент оплачивает его обычной ссылкой на заказ.';
        }
        if (in_array($order->status, [OrderStatus::CANCELLED, OrderStatus::RETURN_PAYMENT], true)) {
            return 'Заказ отменён или возвращён.';
        }
        if ($this->balance->amountDue($order) < 0.01) {
            return 'По заказу нет остатка к доплате.';
        }
        if (! $this->providerAvailable($order)) {
            return 'Способ оплаты заказа не поддерживает онлайн-доплату. Выставьте оплату вручную или смените способ оплаты.';
        }

        return null;
    }

    /**
     * Отправить клиенту ссылку на доплату остатка.
     *
     * @throws \DomainException текст можно показывать менеджеру
     */
    public function request(Order $order, ?int $userId, ?string $reason = null): array
    {
        if ($problem = $this->cannotRequestReason($order)) {
            throw new \DomainException($problem);
        }

        $due = $this->balance->amountDue($order);
        $order->forceFill(['topup_requested_at' => now(), 'topup_requested_by' => $userId])->save();

        $money = number_format($due, 2, ',', ' ').' ₽';
        $note = 'Клиенту отправлена ссылка на доплату '.$money;
        if (filled($reason)) {
            $note .= '. Причина: '.trim($reason);
        }
        $this->history->logNote($order, $note);

        try {
            $this->notifications->notifyTopupRequested($order->fresh(), $due, $reason);
        } catch (\Throwable $exception) {
            Log::error('Failed to queue the top-up notification', ['order_id' => $order->id, 'error' => $exception->getMessage()]);
        }

        return $this->state($order->fresh());
    }

    /** Отозвать ссылку: страница заказа больше не предлагает доплату. Уже созданные платежи не трогаем. */
    public function cancel(Order $order): array
    {
        if ($order->topup_requested_at !== null) {
            $order->forceFill(['topup_requested_at' => null, 'topup_requested_by' => null])->save();
            $this->history->logNote($order, 'Ссылка на доплату отозвана');
        }

        return $this->state($order->fresh());
    }

    /** После платежа-доплаты: пишем в историю и закрываем запрос, когда остаток закрыт. */
    public function paymentCompleted(Payment $payment): void
    {
        $order = Order::query()->find($payment->order_id);
        if (! $order) {
            return;
        }

        $this->history->logNote(
            $order,
            'Доплата '.number_format((float) $payment->amount, 2, ',', ' ').' ₽ получена ('.$payment->provider_label.', платёж №'.$payment->id.')'
        );
        $this->closeIfSettled($order->fresh());
    }

    /** Остаток закрыт или заказ изменили так, что доплата не нужна: снимаем метку, чтобы кнопка не вернулась позже. */
    public function closeIfSettled(Order $order): void
    {
        if ($order->topup_requested_at !== null && $this->balance->amountDue($order) < 0.01) {
            $order->forceFill(['topup_requested_at' => null, 'topup_requested_by' => null])->save();
        }
    }

    /** Платёж-доплата ещё имеет смысл: остаток не меньше суммы платежа (иначе клиент заплатил бы лишнее). */
    public function stillOwed(Payment $payment): bool
    {
        $order = Order::query()->find($payment->order_id);

        return $order !== null
            && $order->payment_status === PaymentStatus::PAID
            && $this->balance->amountDue($order) + 0.005 >= round((float) $payment->amount, 2);
    }

    private function providerAvailable(Order $order): bool
    {
        $method = (string) $order->payment_method;

        if (array_key_exists($method, CloudPaymentsController::WIDGET_METHODS)) {
            return (bool) config('payment.providers.cloudpayment.enabled')
                && filled(config('payment.providers.cloudpayment.public_id'));
        }

        $robokassa = app(RobokassaService::class);
        if ($robokassa->supports($method)) {
            return $robokassa->isAvailable() && $robokassa->isAllowedForOrder($order);
        }

        $yandex = app(YandexPayService::class);

        return $yandex->supports($method) && $yandex->isAvailable();
    }
}
