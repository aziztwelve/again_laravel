<?php

namespace App\Console\Commands;

use App\Services\Delivery\Pochta\PochtaShipmentService;
use App\Services\Delivery\PochtaDeliveryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Обновляет партии Почты России, в которых есть отправления, не принятые в отделении. Принятая партия даёт заказам
 * трек и статус «Отгружен». Затем забирает статус и трек каждого отправления, которое ещё в движении.
 */
class SyncPochtaBatchesCommand extends Command
{
    protected $signature = 'pochta:sync-batches';

    protected $description = 'Обновить партии и отправления Почты России: статус, трек, «Отгружен» принятым';

    public function handle(PochtaShipmentService $service, PochtaDeliveryService $delivery): int
    {
        if (! $delivery->enabled()) {
            return self::SUCCESS;
        }

        $count = $service->syncOpenBatches();
        // Раз в час ищем и то, что менеджер завёл в кабинете Почты без админки.
        $adopted = Cache::add('pochta:adopt', 1, now()->addMinutes(55)) ? $service->adoptFromCabinet() : 0;
        $shipments = $service->syncShipments();
        if ($count + $adopted + $shipments['checked'] > 0) {
            $this->info("Обновлено партий: {$count}, отправлений: {$shipments['checked']} (изменилось {$shipments['changed']}), найдено в кабинете: {$adopted}");
        }

        return self::SUCCESS;
    }
}
