<?php

namespace App\Support;

/**
 * Делит фиксированную скидку на весь заказ между позициями пропорционально их стоимости.
 * Общий расчёт для промокода (PromoCode::allocateFixedDiscount) и разовой ручной скидки заказа.
 */
class FixedDiscountAllocator
{
    /**
     * @param  array<int|string, array{base_unit: float, quantity: int}>  $lines
     * @return array<int|string, float> скидка на одну штуку по ключам позиций
     */
    public static function allocate(float $amount, array $lines): array
    {
        $totalCents = 0;
        $lineCents = [];
        $quantity = [];
        $baseCents = [];
        foreach ($lines as $key => $line) {
            $quantity[$key] = max(1, (int) ($line['quantity'] ?? 1));
            $baseCents[$key] = (int) round(((float) $line['base_unit']) * 100);
            $lineCents[$key] = $baseCents[$key] * $quantity[$key];
            $totalCents += $lineCents[$key];
        }

        $result = [];
        if ($totalCents <= 0) {
            foreach ($lines as $key => $line) {
                $result[$key] = 0.0;
            }

            return $result;
        }

        $budgetCents = min((int) round($amount * 100), $totalCents);

        // 1. Доля каждой позиции с округлением вниз; запоминаем, сколько от неё «не добрали».
        $unitCents = [];
        $remainder = [];
        $allocated = 0;
        foreach ($lines as $key => $line) {
            $ideal = $budgetCents * $lineCents[$key]; // доля в копейках, умноженная на $totalCents
            $unitCents[$key] = min(intdiv(intdiv($ideal, $totalCents), $quantity[$key]), $baseCents[$key]);
            $remainder[$key] = $ideal - $unitCents[$key] * $quantity[$key] * $totalCents;
            $allocated += $unitCents[$key] * $quantity[$key];
        }

        // 2. Недостающие копейки — позициям с наибольшим остатком (при равных — в порядке позиций).
        $leftover = $budgetCents - $allocated;
        $order = array_keys($lines);
        usort($order, fn ($a, $b) => $remainder[$b] <=> $remainder[$a]);

        do {
            $progress = false;
            foreach ($order as $key) {
                if ($leftover <= 0) {
                    break;
                }
                if ($quantity[$key] <= $leftover && $unitCents[$key] < $baseCents[$key]) {
                    $unitCents[$key]++;
                    $leftover -= $quantity[$key];
                    $progress = true;
                }
            }
        } while ($leftover > 0 && $progress);

        foreach ($lines as $key => $line) {
            $result[$key] = (float) ($unitCents[$key] / 100);
        }

        return $result;
    }
}
