<?php

namespace App\Console\Commands;

use App\Services\Payment\PaymentRefundService;
use Illuminate\Console\Command;

class SyncCloudPaymentsRefundsCommand extends Command
{
    protected $signature = 'cloudpayments:sync-refunds';

    protected $description = 'Проверить у CloudPayments возвраты, которые банк ещё не подтвердил: выполненные закрыть, отклонённые показать менеджерам';

    public function handle(PaymentRefundService $service): int
    {
        $result = $service->syncPendingRefunds();

        if (array_sum($result) > 0) {
            $this->info(sprintf(
                'Возвраты: подтверждено %d, отклонено %d, ещё в обработке %d, зависло %d.',
                $result['completed'], $result['declined'], $result['pending'], $result['stuck'],
            ));
        }

        return self::SUCCESS;
    }
}
