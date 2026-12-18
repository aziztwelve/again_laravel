<?php

namespace App\Listeners;

use App\Events\OrderPaid;
use App\Jobs\IssueRedEnvelopeGiftJob;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Акция «Красный конверт»: оплаченный заказ ставит в очередь выдачу подарка. Сбой не должен ломать проведение оплаты.
 *
 * Регистрируется явно в EventServiceProvider. Параметр handle намеренно без типа: Laravel сам находит слушатели
 * в app/Listeners по типу параметра, и слушатель сработал бы дважды.
 */
class IssueRedEnvelopeGift
{
    public function handle(mixed $event): void
    {
        if (! $event instanceof OrderPaid) {
            return;
        }

        try {
            // После коммита: событие может прийти внутри транзакции создания заказа.
            IssueRedEnvelopeGiftJob::dispatch((int) $event->order->id)->afterCommit();
        } catch (Throwable $exception) {
            Log::error('Не удалось поставить выдачу подарка «Красный конверт» в очередь', [
                'order_id' => $event->order->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
