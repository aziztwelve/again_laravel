<?php

namespace App\Models\Concerns;

use DateTimeInterface;

/**
 * Даты начала и окончания (промокод, акция, скидка) в JSON отдаются как календарная дата и время без часового пояса:
 * «2026-12-31T23:59:59». По умолчанию Laravel переводит момент в UTC («2026-12-31T20:59:59.000000Z»), и в браузере
 * с другим поясом (например, UTC+5) день окончания превращается в следующий; при сохранении формы дата уезжает вперёд.
 * Строка без пояса браузер читает как местное время, поэтому календарный день у всех сотрудников один.
 *
 * Модель перечисляет такие поля в свойстве $wallClockDates. Касты не меняются: у кастов с форматом
 * запись строки вида «...T00:00:00.000Z» не преобразуется и MySQL её отвергает.
 */
trait SerializesWallClockDates
{
    public function attributesToArray()
    {
        $attributes = parent::attributesToArray();

        foreach ($this->wallClockDates ?? [] as $key) {
            if (! array_key_exists($key, $attributes)) {
                continue; // поле скрыто или не выбрано запросом
            }

            $value = $this->getAttribute($key);
            $attributes[$key] = $value instanceof DateTimeInterface ? $value->format('Y-m-d\TH:i:s') : null;
        }

        return $attributes;
    }
}
