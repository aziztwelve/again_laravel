<?php

namespace App\Services\Payment;

use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\Task;
use App\Models\TaskPriority;
use App\Models\TaskStatus;
use App\Models\User;
use App\Services\Notifications\OrderNotificationService;
use App\Services\Order\OrderHistoryService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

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
        string $status = PaymentRefund::STATUS_COMPLETED,
    ): PaymentRefund {
        // Уведомление провайдера подтвердило возврат, который у нас ждал подтверждения: клиент узнаёт об этом сейчас.
        $becameCompleted = false;

        $refund = DB::transaction(function () use ($payment, $amount, $source, $providerRefundId, $userId, $reason, $providerData, $status, &$becameCompleted) {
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
                $last = PaymentRefund::query()->where('payment_id', $locked->id)->where('status', PaymentRefund::STATUS_COMPLETED)->latest('id')->first();
                if ($last) {
                    return $keepWebhook($last);
                }
            }

            if ($providerRefundId !== null) {
                $existing = PaymentRefund::query()->where('provider_refund_id', $providerRefundId)->first();
                if ($existing) {
                    $existing = $keepWebhook($existing);
                    // Refund-уведомление приходит, когда деньги вернулись: ждавший или отклонённый возврат становится выполненным.
                    if ($source === PaymentRefund::SOURCE_WEBHOOK && ! $existing->isCompleted()) {
                        $this->markCompleted($existing, $locked);
                        $becameCompleted = true;
                    }

                    return $existing;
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
                        $sameFromApi = $keepWebhook($sameFromApi);
                        if (! $sameFromApi->isCompleted()) {
                            $this->markCompleted($sameFromApi, $locked);
                            $becameCompleted = true;
                        }

                        return $sameFromApi;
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
                'status' => $status,
                'status_checked_at' => $status === PaymentRefund::STATUS_COMPLETED ? null : now(),
            ]);

            // Платёж «Возвращён» только когда подтверждёнными возвратами вернулась вся сумма: возврат в обработке его не меняет.
            if ($status === PaymentRefund::STATUS_COMPLETED && $locked->isFullyRefunded() && $locked->status !== Payment::STATUS_REFUNDED) {
                $locked->update(['status' => Payment::STATUS_REFUNDED]);
            }

            return $refund;
        });

        // Клиенту уходит одно сообщение на каждый подтверждённый возврат. Возврат в обработке и отклонённый не
        // сообщаются: деньги ещё не вернулись.
        $created = $refund->wasRecentlyCreated && $refund->isCompleted();
        if (($created || $becameCompleted) && $source !== PaymentRefund::SOURCE_LEGACY) {
            if ($becameCompleted) {
                $this->noteOnOrder($refund, 'Возврат '.$this->money($refund->amount).' по платежу №'.$refund->payment_id.' подтверждён по уведомлению провайдера.');
            }
            $this->notifyCustomer($refund);
        }

        return $refund;
    }

    /** Выполненным возврат считается только после подтверждения; платёж «Возвращён», когда вернулась вся сумма. */
    private function markCompleted(PaymentRefund $refund, Payment $lockedPayment): void
    {
        $refund->update(['status' => PaymentRefund::STATUS_COMPLETED, 'failure_reason' => null, 'status_checked_at' => now()]);

        // Акция «Красный конверт»: после возврата менеджер решает, оставить ли сертификат за этот заказ.
        try {
            $order = Order::query()->find($refund->order_id);
            if ($order) {
                app(\App\Services\RedEnvelope\RedEnvelopeRevokeService::class)->reviewOrder($order);
            }
        } catch (Throwable $exception) {
            Log::warning('Красный конверт: не удалось проверить заказ после возврата', ['refund_id' => $refund->id, 'error' => $exception->getMessage()]);
        }

        if ($lockedPayment->isFullyRefunded() && $lockedPayment->status !== Payment::STATUS_REFUNDED) {
            $lockedPayment->update(['status' => Payment::STATUS_REFUNDED]);
        }
    }

    /**
     * Банк подтвердил возврат (проверка статуса): запись становится выполненной, клиент получает сообщение.
     */
    public function complete(PaymentRefund $refund): PaymentRefund
    {
        $changed = false;
        DB::transaction(function () use ($refund, &$changed) {
            $payment = Payment::query()->lockForUpdate()->findOrFail($refund->payment_id);
            $row = PaymentRefund::query()->lockForUpdate()->findOrFail($refund->id);
            if ($row->isCompleted()) {
                return;
            }
            $this->markCompleted($row, $payment);
            $changed = true;
        });

        $refund->refresh();
        if ($changed) {
            $this->noteOnOrder($refund, 'Возврат '.$this->money($refund->amount).' по платежу №'.$refund->payment_id.' подтверждён банком.');
            $this->notifyCustomer($refund);
        }

        return $refund;
    }

    /**
     * Банк отклонил возврат: деньги клиенту не вернулись. Запись остаётся как след попытки, платёж снова можно
     * возвращать. Менеджер узнаёт из истории заказа и задачи (если отказ нашли не на его глазах).
     */
    public function decline(PaymentRefund $refund, ?string $reason = null, bool $alertManagers = true): PaymentRefund
    {
        $changed = false;
        DB::transaction(function () use ($refund, $reason, &$changed) {
            $payment = Payment::query()->lockForUpdate()->findOrFail($refund->payment_id);
            $row = PaymentRefund::query()->lockForUpdate()->findOrFail($refund->id);
            if (! $row->isPending()) {
                return;
            }

            $row->update(['status' => PaymentRefund::STATUS_DECLINED, 'failure_reason' => $reason, 'status_checked_at' => now()]);
            // Платёж мог быть помечен «Возвращён» по этому возврату (так было, пока ответ API считали итогом).
            if ($payment->status === Payment::STATUS_REFUNDED && ! $payment->isFullyRefunded()) {
                $payment->update(['status' => Payment::STATUS_COMPLETED]);
            }
            $changed = true;
        });

        $refund->refresh();
        if ($changed) {
            $text = 'Банк отклонил возврат '.$this->money($refund->amount).' по платежу №'.$refund->payment_id
                .($reason ? ': '.$reason : '').'. Деньги клиенту не вернулись, возврат можно повторить.';
            $this->noteOnOrder($refund, $text);
            if ($alertManagers) {
                $this->createManagerTask($refund, 'Возврат не прошёл: заказ №'.$this->orderNumber($refund), $text);
            }
        }

        return $refund;
    }

    /**
     * Узнать у провайдера итог возврата, который ждёт подтверждения. Не получилось спросить — запись остаётся
     * в обработке и проверится в следующий раз.
     *
     * @return string итоговый статус записи
     */
    public function syncRefund(PaymentRefund $refund, bool $alertManagers = true): string
    {
        $refund->refresh();
        if (! $refund->isPending()) {
            return $refund->status;
        }

        $payment = $refund->payment;
        $transactionId = str_starts_with((string) $refund->provider_refund_id, 'cp-') ? substr((string) $refund->provider_refund_id, 3) : null;
        if (! $payment || $payment->provider !== 'cloudpayment' || ! $transactionId) {
            return $refund->status;
        }

        try {
            $provider = app('payment')->provider('cloudpayment');
            $state = $provider instanceof CloudPaymentProvider ? $provider->refundStatus($transactionId) : ['status' => 'unknown', 'reason' => null];
        } catch (Throwable $exception) {
            Log::warning('CloudPayments: не удалось проверить статус возврата', ['refund_id' => $refund->id, 'error' => $exception->getMessage()]);
            $state = ['status' => 'unknown', 'reason' => null];
        }

        match ($state['status']) {
            'completed' => $this->complete($refund),
            'declined' => $this->decline($refund, $state['reason'], $alertManagers),
            default => $refund->update(['status_checked_at' => now()]),
        };

        return $refund->fresh()->status;
    }

    /**
     * Проверка всех возвратов, ждущих подтверждения (расписание). Возврат, который банк не подтвердил за три дня,
     * остаётся в обработке, но один раз попадает менеджерам: молча зависшие возвраты были причиной этой доработки.
     *
     * @return array{completed: int, declined: int, pending: int, stuck: int}
     */
    public function syncPendingRefunds(): array
    {
        $counts = ['completed' => 0, 'declined' => 0, 'pending' => 0, 'stuck' => 0];

        PaymentRefund::query()->where('status', PaymentRefund::STATUS_PENDING)->orderBy('id')->limit(200)->get()
            ->each(function (PaymentRefund $refund) use (&$counts) {
                $status = $this->syncRefund($refund);
                $counts[$status] = ($counts[$status] ?? 0) + 1;

                if ($status === PaymentRefund::STATUS_PENDING && $refund->created_at?->lt(now()->subDays(3)) && blank($refund->failure_reason)) {
                    $text = 'Банк не подтвердил возврат '.$this->money($refund->amount).' по платежу №'.$refund->payment_id.' за три дня. Проверьте его в кабинете CloudPayments.';
                    $refund->update(['failure_reason' => 'Нет подтверждения от банка более трёх дней']);
                    $this->noteOnOrder($refund, $text);
                    $this->createManagerTask($refund, 'Возврат завис: заказ №'.$this->orderNumber($refund), $text);
                    $counts['stuck']++;
                }
            });

        return $counts;
    }

    private function money(float|string $amount): string
    {
        return number_format((float) $amount, 2, ',', ' ').' ₽';
    }

    private function orderNumber(PaymentRefund $refund): string
    {
        $order = Order::query()->find($refund->order_id);

        return (string) ($order?->order_number ?: $refund->order_id);
    }

    /** Запись в историю заказа. Сбой записи не должен ломать обработку возврата. */
    private function noteOnOrder(PaymentRefund $refund, string $text): void
    {
        try {
            $order = Order::query()->find($refund->order_id);
            if ($order) {
                $this->historyService->logNote($order, $text);
            }
        } catch (Throwable $exception) {
            Log::warning('Не удалось записать возврат в историю заказа', ['refund_id' => $refund->id, 'error' => $exception->getMessage()]);
        }
    }

    /** Задача менеджерам по заказу: автором ставим того, кто запускал возврат, а без него первого пользователя. */
    private function createManagerTask(PaymentRefund $refund, string $title, string $description): void
    {
        try {
            $status = TaskStatus::query()->where('slug', 'novyi')->first() ?? TaskStatus::query()->orderBy('order')->first();
            $priority = TaskPriority::query()->where('slug', 'vysokii')->first() ?? TaskPriority::query()->orderByDesc('level')->first();
            $creator = $refund->user_id ?: User::query()->orderBy('id')->value('id');
            if (! $status || ! $priority || ! $creator) {
                Log::warning('Задача по возврату не создана: нет статуса, приоритета или пользователя', ['refund_id' => $refund->id]);

                return;
            }

            Task::create([
                'title' => $title,
                'description' => $description,
                'status_id' => $status->id,
                'priority_id' => $priority->id,
                'creator_id' => $creator,
                'assignee_id' => $refund->user_id,
                'order_id' => $refund->order_id,
            ]);
        } catch (Throwable $exception) {
            Log::warning('Не удалось создать задачу по возврату', ['refund_id' => $refund->id, 'error' => $exception->getMessage()]);
        }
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
            $accepted = app('payment')->refundPayment($payment, $amount);
            $refund = $payment->refunds()->where('id', '>', $before)->latest('id')->first();

            if (! $accepted) {
                // Банк отказал сразу: запись осталась следом попытки, автор и причина нужны и ей.
                $refund?->update(['user_id' => $userId, 'reason' => $reason, 'kind' => $kind]);
                if (! $refund?->isDeclined()) {
                    throw new \DomainException('Платёжный провайдер отклонил возврат.');
                }
                $why = filled($refund->failure_reason) ? ' Причина: '.$refund->failure_reason.'.' : '';
                throw new \DomainException('Банк отклонил возврат, деньги клиенту не вернулись.'.$why.' Повторите позже.');
            }

            // Запись возврата делает провайдер сразу после ответа API; здесь добавляем автора и причину.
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
                'pending' => $payment->pendingRefundAmount(),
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
            $pending = $payment->pendingRefundAmount();
            if ($pending > 0.001) {
                throw new \DomainException('Возврат '.$this->money($pending).' по этому платежу уже отправлен в банк и ждёт подтверждения. Статус обновится сам; повторить можно, если банк откажет.');
            }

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
            .' ('.$payment->provider_label.'): '.$how
            .($refund->isPending() ? ', отправлен в банк, ждём подтверждения' : '');
        if (filled($refund->reason)) {
            $text .= '. Причина: '.$refund->reason;
        }

        $this->historyService->logNote($order, $text);
    }
}
