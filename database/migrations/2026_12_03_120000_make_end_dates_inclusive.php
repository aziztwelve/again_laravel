<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Даты окончания промокодов, акций и скидок из админки хранились как «20.09 00:00:00», и в сам день окончания
 * они уже не действовали. Переводим такие значения (время ровно 00:00:00) на конец этого дня, 23:59:59.
 * Значения с другим временем, например из импорта, не трогаем. updated_at не меняется.
 */
return new class extends Migration
{
    private const COLUMNS = [
        ['promo_codes', 'expires_at'],
        ['promotions', 'ends_at'],
        ['discounts', 'ends_at'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as [$table, $column]) {
            DB::update("UPDATE {$table} SET {$column} = TIMESTAMP(DATE({$column}), '23:59:59') WHERE {$column} IS NOT NULL AND TIME({$column}) = '00:00:00'");
        }
    }

    public function down(): void
    {
        // Откат не нужен: прежнее значение (00:00:00 того же дня) выставлять нельзя, иначе акции снова закончатся на день раньше.
    }
};
