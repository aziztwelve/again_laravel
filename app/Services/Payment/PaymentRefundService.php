<?php

namespace App\Services\Payment;

use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Services\Notifications\OrderNotificationService;
use App\Services\Order\OrderHistoryService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Возвраты по платежам: запись возврата и частичный возврат из админки.
 *
 * Возврат делает только менеджер кнопкой с подтверждением (решение Q1 в docs/tasks/order-edit-scenarios.md).
 * Через API можно вернуть часть суммы у CloudPayments. У Robokassa, Яндекс Пэй и ЮKassa частичный возврат
 * делается в кабинете провайдера, а здесь менеджер отмечает его выполненным вручную (решение Q7):
 * сумма попадает в записи возврата и в историю заказа.
 */
class PaymentRefundService
{
    /** Провайдеры, у которых часть суммы возвращается через API из админки. */
    public const API_PARTIAL_PROVIDERS = ['cloudpayment'];

    public function __construct(protected OrderHistoryService $historyService) {}

    /** Как вернуть деньги по платежу: через API провайдера или в его кабинете с ручной отметкой. */
    public function mode(Payment $payment): string
    {
        return in_array($payment->provider, self::API_PARTIAL_PROVIDERS, true) ? 'api' : 'manual';
    }

    /**
     * Записать возврат (идемпотентно по provider_refund_id). Платёж помечается «Возвращён» только когда
     * вернулась вся его сумма; частичный возврат оставляет его «Оплачен».
     */
    public function record(
        Payment $payment,
        float $amount,
        string $source,
        ?string $providerRefundId = null,
        ?int $userId = null,
        ?string $reason = null,
        ?array $providerData = null,
    ): PaymentRefund {
        $refund = DB::transaction(function () use ($payment, $amount, $source, $providerRefundId, $userId, $reason, $providerData) {
            // Блокировка платежа: API-ответ и вебхук провайдера об одном возврате не должны записаться дважды.
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            // Уведомление провайдера о возврате, который уже записан: сохраняем его данные в запись. У СБП итог
            // возврата («Завершён» или «Отклонён») приходит только уведомлением, а не в ответе на запрос возврата.
            $keepWebhook = function (PaymentRefund $row) use ($source, $providerData): PaymentRefund {
                if ($source === PaymentRefund::SOURCE_WEBHOOK && $providerData) {
                    $row->update(['provider_data' => array_merge($row->provider_data ?? [], $providerData)]);
                }

                return $row;
            };

            // Платёж уже возвращён целиком (в том числе до учёта частичных возвратов): повтор уведомления
            // провайдера с другим номером не добавляет ещё один возврат.
            if ($locked->status === Payment::STATUS_REFUNDED && $source === PaymentRefund::SOURCE_WEBHOOK) {
                $last = PaymentRefund::query()->where('payment_id', $locked->id)->latest('id')->first();
                if ($last) {
                    return $keepWebhook($last);
                }
            }

            if ($providerRefundId !== null) {
                $existing = PaymentRefund::query()->where('provider_refund_id', $providerRefundId)->first();
                if ($existing) {
                    return $keepWebhook($existing);
                }

                // Ответ API не назвал номер возврата, а вебхук о нём пришёл: это та же запись, а не второй возврат.
                if ($source === PaymentRefund::SOURCE_WEBHOOK) {
                    $sameFromApi = PaymentRefund::query()
                        ->where('payment_id', $locked->id)
                        ->where('source', PaymentRefund::SOURCE_API)
                        ->whereNull('provider_refund_id')
                        ->where('amount', round($amount, 2))
                        ->where('created_at', '>=', now()->subMinutes(15))
                        ->latest('id')
                        ->first();
                    if ($sameFromApi) {
                        $sameFromApi->update(['provider_refund_id' => $providerRefundId]);

                        return $keepWebhook($sameFromApi);
                    }
                }
            }

            $refund = PaymentRefund::create([
                'payment_id' => $locked->id,
                'order_id' => $locked->order_id,
                'amount' => round($amount, 2),
                'source' => $source,
                'provider_refund_id' => $providerRefundId,
                'user_id' => $userId,
                'reason' => $reason,
                'provider_data' => $providerData,
            ]);

            if ($locked->refundableAmount() <= 0 && $locked->status !== Payment::STATUS_REFUNDED) {
                $locked->update(['status' => Payment::STATUS_REFUNDED]);
            }

            return $refund;
        });

        // Клиенту уходит одно сообщение на новый возврат; найденная или усыновлённая запись не создавалась заново.
        if ($refund->wasRecentlyCreated && $source !== PaymentRefund::SOURCE_LEGACY) {
            $this->notifyCustomer($refund);
        }

        return $refund;
    }

    /** Сообщение клиенту о возврате. Сбой отправки не должен ломать сам возврат: деньги уже вернули. */
    private function notifyCustomer(PaymentRefund $refund): void
    {
        try {
            $order = Order::query()->with('client.profile')->find($refund->order_id);
            if ($order) {
                app(OrderNotificationService::class)->notifyOrderRefunded($order, $refund);
            }
        } catch (\Throwable $exception) {
            Log::error('Failed to queue the refund notification', [
                'refund_id' => $refund->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Вернуть часть суммы платежа через API провайдера.
     *
     * @throws \DomainException текст можно показывать менеджеру
     */
    public function refundViaApi(Order $order, Payment $payment, float $amount, ?int $userId, ?string $reason, string $kind = PaymentRefund::KIND_BALANCE): PaymentRefund
    {
        $amount = round($amount, 2);
        $this->assertRefundable($order, $payment, $amount);

        if ($this->mode($payment) !== 'api') {
            throw new \DomainException($this->manualInstruction($payment));
        }

        // Двойной клик и два менеджера одновременно: пока идёт возврат по платежу, второй не стартует.
        $lock = Cache::lock('payment-refund:'.$payment->id, 60);
        if (! $lock->get()) {
            throw new \DomainException('Возврат по этому платежу уже выполняется. Подождите минуту и обновите карточку заказа.');
        }

        try {
            $payment->refresh();
            $this->assertRefundable($order, $payment, $amount);

            $before = (int) $payment->refunds()->max('id');
            if (! app('payment')->refundPayment($payment, $amount)) {
                throw new \DomainException('Платёжный провайдер отклонил возврат.');
            }

            // Запись возврата делает провайдер сразу после ответа API; здесь добавляем автора и причину.
            $refund = $payment->refunds()->where('id', '>', $before)->latest('id')->first();
            if (! $refund) {
                $refund = $this->record($payment, $amount, PaymentRefund::SOURCE_API, null, $userId, $reason);
                $refund->update(['kind' => $kind]);
            } else {
                $refund->update(['user_id' => $userId, 'reason' => $reason, 'kind' => $kind]);
            }
        } finally {
            $lock->release();
        }

        $this->logRefund($order, $payment, $refund);

        return $refund;
    }

    /**
     * Отметить возврат, сделанный в кабинете провайдера (например, частичный возврат Robokassa).
     *
     * @throws \DomainException
     */
    public function markManual(Order $order, Payment $payment, float $amount, ?int $userId, ?string $reason, string $kind = PaymentRefund::KIND_BALANCE): PaymentRefund
    {
        $amount = round($amount, 2);
        $this->assertRefundable($order, $payment, $amount);

        $refund = $this->record($payment, $amount, PaymentRefund::SOURCE_MANUAL, null, $userId, $reason);
        $refund->update(['kind' => $kind]);
        $this->logRefund($order, $payment, $refund);

        return $refund;
    }

    /** Платежи заказа, по которым ещё можно вернуть деньги, для окна возврата в карточке. */
    public function refundablePayments(Order $order): array
    {
        return Payment::query()
            ->where('order_id', $order->id)
            ->whereIn('status', [Payment::STATUS_COMPLETED])
            ->orderByDesc('id')
            ->get()
            ->map(fn (Payment $payment) => [
                'id' => $payment->id,
                'provider' => $payment->provider,
                'provider_label' => $payment->provider_label,
                'amount' => (float) $payment->amount,
                'refunded' => $payment->refundedAmount(),
                'refundable' => $payment->refundableAmount(),
                'mode' => $this->mode($payment),
                'paid_at' => $payment->updated_at?->toIso8601String(),
            ])
            ->filter(fn (array $row) => $row['refundable'] > 0)
            ->values()
            ->all();
    }

    public function manualInstruction(Payment $payment): string
    {
        return match ($payment->provider) {
            'robokassa' => 'Частичный возврат Robokassa делается в кабинете Robokassa. Сделайте его там и отметьте здесь как выполненный.',
            'yandexpay' => 'Частичный возврат Яндекс Пэй делается в кабинете Яндекс Пэй. Сделайте его там и отметьте здесь как выполненный.',
            default => 'Для этого провайдера возврат делается в его кабинете. Сделайте его там и отметьте здесь как выполненный.',
        };
    }

    /** @throws \DomainException */
    private function assertRefundable(Order $order, Payment $payment, float $amount): void
    {
        if ((int) $payment->order_id !== (int) $order->id) {
            throw new \DomainException('Платёж не относится к этому заказу.');
        }
        if ($payment->status !== Payment::STATUS_COMPLETED) {
            throw new \DomainException('Вернуть можно только оплаченный платёж.');
        }
        if ($amount < 0.01) {
            throw new \DomainException('Укажите сумму возврата больше нуля.');
        }

        $refundable = $payment->refundableAmount();
        if ($amount > $refundable + 0.001) {
            throw new \DomainException('Сумма возврата больше доступной по платежу: '.number_format($refundable, 2, ',', ' ').' ₽.');
        }
    }

    private function logRefund(Order $order, Payment $payment, PaymentRefund $refund): void
    {
        $how = match ($refund->source) {
            PaymentRefund::SOURCE_MANUAL => 'возврат сделан в кабинете провайдера, отмечен вручную',
            PaymentRefund::SOURCE_WEBHOOK => 'по уведомлению провайдера',
            default => 'через платёжную систему',
        };

        $what = $refund->kind === PaymentRefund::KIND_COMPENSATION ? 'Компенсация клиенту ' : 'Возврат ';
        $text = $what.number_format((float) $refund->amount, 2, ',', ' ').' ₽ по платежу №'.$payment->id
            .' ('.$payment->provider_label.'): '.$how;
        if (filled($refund->reason)) {
            $text .= '. Причина: '.$refund->reason;
        }

        $this->historyService->logNote($order, $text);
    }
}
