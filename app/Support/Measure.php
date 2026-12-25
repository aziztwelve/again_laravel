<?php

namespace App\Support;

/**
 * Общие правила для веса и габаритов товаров при передаче в службы доставки
 * (СДЭК, Яндекс.Доставка).
 */
final class Measure
{
    /** Меньше этого числа — килограммы, от него — граммы (товаров легче 5 г и тяжелее 5 кг в магазине нет). */
    private const KILOGRAMS_LIMIT = 5;

    /**
     * Вес для карточки товара: в базе и в админке он хранится в килограммах, как в МойСклад.
     * Число от 5 введено в граммах (117) и переводится в килограммы (0.117).
     */
    public static function kilograms(mixed $value): float
    {
        if (! is_numeric($value) || (float) $value <= 0) {
            return 0.0;
        }

        $value = (float) $value;

        return round($value < self::KILOGRAMS_LIMIT ? $value : $value / 1000, 3);
    }

    /**
     * Вес товара в граммах или null, если веса нет.
     *
     * В карточках товаров вес в килограммах (см. kilograms), службам доставки нужны
     * граммы. Значения от 5 считаем уже переведёнными в граммы.
     */
    public static function grams(mixed $value): ?int
    {
        if (! is_numeric($value) || (float) $value <= 0) {
            return null;
        }

        $grams = (float) $value < self::KILOGRAMS_LIMIT ? (float) $value * 1000 : (float) $value;

        return max(1, (int) round($grams));
    }

    /**
     * Первое положительное число из списка или null.
     *
     * Нельзя использовать `$a ?: $b`: decimal-касты Eloquent отдают строку
     * «0.000», а она в PHP истинна, и запасное значение не подставлялось
     * (вес варианта 0.000 превращался в 1 г вместо веса товара).
     */
    public static function firstPositive(mixed ...$values): ?float
    {
        foreach ($values as $value) {
            if (is_numeric($value) && (float) $value > 0) {
                return (float) $value;
            }
        }

        return null;
    }
}
