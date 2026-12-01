<?php

namespace App\Services\MoySklad;

/**
 * МойСклад (и сканер при отгрузке) не принимает один и тот же товар двумя строками: нужна одна строка
 * с суммарным количеством. На сайте подарок по акции остаётся отдельной строкой заказа (цена 0, пометка
 * «подарок»), поэтому перед отправкой позиции с одним товаром (вариантом) объединяются.
 */
trait MergesPositions
{
    /**
     * Позиции с одним товаром складываются: количество суммируется, цена за штуку считается так, чтобы
     * сумма строки осталась прежней (одна платная штука и одна подарочная дадут 2 шт. по половине цены).
     * Если сумму нельзя разделить на копейки нацело, строка может отличаться от суммы заказа
     * на несколько копеек.
     *
     * Скидку позиции не учитываем: сайт отправляет итоговую цену (discount всегда 0).
     *
     * @param  array<int, array<string, mixed>>  $positions позиции в формате МойСклад (цена в копейках)
     * @return array<int, array<string, mixed>>
     */
    protected function mergePositionsByAssortment(array $positions): array
    {
        $groups = [];

        foreach ($positions as $position) {
            $key = (string) ($position['assortment']['meta']['href'] ?? '');
            if ($key === '') {
                // Позицию без товара не объединяем.
                $key = 'single-'.count($groups);
            }

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'position' => $position,
                    'quantity' => (float) $position['quantity'],
                    'amount' => (float) $position['price'] * (float) $position['quantity'],
                    'reserve' => (float) ($position['reserve'] ?? 0),
                ];
                continue;
            }

            $quantity = (float) $position['quantity'];

            $groups[$key]['quantity'] += $quantity;
            $groups[$key]['amount'] += (float) $position['price'] * $quantity;
            $groups[$key]['reserve'] += (float) ($position['reserve'] ?? 0);
        }

        return array_values(array_map(function (array $group): array {
            $position = $group['position'];
            $position['quantity'] = $group['quantity'];

            if ($group['quantity'] > 0) {
                $position['price'] = (int) round($group['amount'] / $group['quantity']);
            }

            if (array_key_exists('reserve', $position)) {
                $position['reserve'] = $group['reserve'];
            }

            return $position;
        }, $groups));
    }
}
