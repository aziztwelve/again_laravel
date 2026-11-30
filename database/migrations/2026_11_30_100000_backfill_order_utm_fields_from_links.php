<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Заказы, пришедшие по UTM-метке, хранили только utm_link_id, а utm_source, utm_campaign и
 * остальные поля оставались пустыми. Копируем параметры метки в такие заказы (только если у
 * заказа все utm_* пусты, поэтому повторный запуск ничего не меняет).
 */
return new class extends Migration
{
    private const FIELDS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];

    public function up(): void
    {
        // Метки берём вместе с удалёнными: заказ к ним всё равно относится.
        $links = DB::table('utm_links')->get(['id', ...self::FIELDS])->keyBy('id');

        DB::table('orders')
            ->whereNotNull('utm_link_id')
            ->whereNull('utm_source')
            ->whereNull('utm_medium')
            ->whereNull('utm_campaign')
            ->whereNull('utm_content')
            ->whereNull('utm_term')
            ->orderBy('id')
            ->select('id', 'utm_link_id')
            ->chunkById(500, function ($orders) use ($links) {
                foreach ($orders as $order) {
                    $link = $links->get($order->utm_link_id);
                    if (! $link) {
                        continue;
                    }

                    $values = array_filter(
                        array_intersect_key((array) $link, array_flip(self::FIELDS)),
                        fn ($value) => $value !== null && $value !== ''
                    );

                    if ($values) {
                        DB::table('orders')->where('id', $order->id)->update($values);
                    }
                }
            });
    }

    public function down(): void
    {
        // Данные не откатываем: до миграции эти поля были пустыми, а метка не менялась.
    }
};
