<?php

namespace App\Models\Concerns;

use Carbon\Carbon;
use DateTimeInterface;

/**
 * Дата окончания в админке выбирается без времени: форма присылает «2026-09-20T00:00:00.000Z».
 * Если сохранить её как есть, акция заканчивается в 00:00 этого дня, то есть в сам день окончания уже не действует.
 * Поэтому значение без времени (ровно 00:00:00) превращается в конец этого дня (23:59:59): дата окончания
 * действует включительно. Значение с временем (например, из импорта) остаётся как есть.
 */
trait NormalizesInclusiveEndDate
{
    /**
     * @param  mixed  $value  строка, Carbon/DateTime или null
     * @return string|null значение для записи в базу
     */
    protected function inclusiveEndDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $date = $value instanceof DateTimeInterface ? Carbon::instance($value) : Carbon::parse($value);

        if ($date->format('H:i:s') === '00:00:00') {
            $date = $date->endOfDay();
        }

        return $date->format($this->getDateFormat());
    }
}
