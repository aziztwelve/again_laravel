<?php

use App\Services\Delivery\PochtaDeliveryService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Способ доставки «Почта РФ: Постамат». Пока Почта открыта не всем (POCHTA_PUBLIC=false), его видят только
 * тестировщики: код есть в PochtaDeliveryService::METHOD_CODES, поэтому сначала выкатывается код, потом миграция.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('delivery_methods')->updateOrInsert(
            ['code' => 'russian_post_postamat'],
            [
                'name' => 'Почта РФ: Постамат',
                'description' => 'Получение в постамате Почты России',
                'provider_class' => PochtaDeliveryService::class,
                'settings' => json_encode(['kind' => 'postamat', 'company' => 'pochta'], JSON_UNESCAPED_UNICODE),
                'is_active' => true,
                'deleted_at' => null,
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );
    }

    /** С оформленными заказами способ не удаляем, а выключаем: заказ должен помнить, как его доставляли. */
    public function down(): void
    {
        $method = DB::table('delivery_methods')->where('code', 'russian_post_postamat');
        $used = DB::table('orders')->where('delivery_method_id', (clone $method)->value('id'))->exists();
        $used ? $method->update(['is_active' => false]) : $method->delete();
    }
};
