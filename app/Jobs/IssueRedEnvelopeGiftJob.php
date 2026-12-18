<?php

namespace App\Jobs;

use App\Models\Order;
use App\Services\RedEnvelope\RedEnvelopeIssueService;
use App\Services\RedEnvelope\RedEnvelopeNotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Акция «Красный конверт»: после оплаты записать заказ в акцию, выдать подарок и поставить письмо в очередь.
 * Повторный запуск по тому же заказу безопасен: журнал уникален по паре «конверт + заказ», письмо — по записи журнала.
 */
class IssueRedEnvelopeGiftJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public int $orderId)
    {
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(RedEnvelopeIssueService $issues, RedEnvelopeNotificationService $notifications): void
    {
        $order = Order::query()->find($this->orderId);
        if (! $order) {
            Log::warning('Красный конверт: заказ не найден', ['order_id' => $this->orderId]);

            return;
        }

        $issue = $issues->issueForOrder($order);
        if (! $issue) {
            return;
        }

        $notifications->sendGift($issue);
    }
}
