<?php

namespace App\Observers;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\RedEnvelopeIssue;
use App\Services\RedEnvelope\RedEnvelopeRevokeService;
use App\Events\OrderPaid;
use App\Jobs\PushOrderTracksToMoySkladJob;
use App\Jobs\SyncOrderToMoySkladJob;

class OrderObserver
{
    public function updated(Order $order): void
    {
        // Ручная отметка оплаты должна использовать тот же мост, что и
        // платёжные webhook-и, а не устаревший синхронный createShipment().
        if ($order->isDirty('payment_status') && $order->isPaid()) {
            OrderPaid::dispatch($order->fresh(['deliveryMethod']));
        }

        $this->syncRedEnvelope($order);

        // Трек-номер перевозчик назначает уже после оформления заказа: передаём его
        // в МойСклад, если заказ туда уже выгружен.
        if ($order->wasChanged('tracking_number') && filled($order->moysklad_order_uuid)) {
            // Только трек отправляем отдельно: полная выгрузка вернула бы в МойСклад статус сайта.
            if ($order->wasChanged(['status', 'payment_status', 'delivery_method_id', 'delivery_cost'])) {
                SyncOrderToMoySkladJob::dispatch($order->id);
            } else {
                PushOrderTracksToMoySkladJob::dispatch($order->id)->afterCommit();
            }
        }
    }

    /**
     * Акция «Красный конверт»: отмена заказа отзывает сертификат, возврат и правка состава ставят пометку
     * «нужно решение менеджера». Сбой не должен ломать сохранение заказа.
     */
    private function syncRedEnvelope(Order $order): void
    {
        if (! $order->wasChanged(['status', 'payment_status', 'total_amount'])) {
            return;
        }

        try {
            if (! RedEnvelopeIssue::query()->where('order_id', $order->id)->exists()) {
                return;
            }

            $service = app(RedEnvelopeRevokeService::class);
            if ($order->wasChanged('status') && $order->status === OrderStatus::CANCELLED) {
                $service->revokeForCancelledOrder($order);
            } else {
                $service->reviewOrder($order);
            }
        } catch (\Throwable $exception) {
            app(RedEnvelopeRevokeService::class)->logFailure('не удалось проверить заказ после изменения', $order, $exception);
        }
    }
}
