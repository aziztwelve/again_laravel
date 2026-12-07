<?php

namespace App\Console\Commands;

use App\Services\Delivery\Pochta\PochtaShipmentService;
use App\Services\Delivery\PochtaDeliveryService;
use Illuminate\Console\Command;

/**
 * Обновляет партии Почты России, в которых есть отправления, не принятые в отделении. Принятая партия даёт заказам
 * трек и статус «Отгружен». Без открытых партий команда ничего не запрашивает у Почты.
 */
class SyncPochtaBatchesCommand extends Command
{
    protected $signature = 'pochta:sync-batches';

    protected $description = 'Обновить статус партий Почты России, выдать трек и «Отгружен» принятым';

    public function handle(PochtaShipmentService $service, PochtaDeliveryService $delivery): int
    {
        if (! $delivery->enabled()) {
            return self::SUCCESS;
        }

        $count = $service->syncOpenBatches();
        if ($count > 0) {
            $this->info("Обновлено партий: {$count}");
        }

        return self::SUCCESS;
    }
}
