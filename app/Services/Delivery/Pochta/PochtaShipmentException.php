<?php

namespace App\Services\Delivery\Pochta;

use RuntimeException;

/**
 * Отправление нельзя оформить или Почта отказала. Текст понятен менеджеру и показывается как есть.
 * Код — HTTP-статус для ответа админки: 422 (данные), 409 (уже сделано), 502 (Почта недоступна).
 */
class PochtaShipmentException extends RuntimeException
{
    /** @param  array<int, string>  $errors  отдельные причины, если Почта назвала несколько */
    public function __construct(string $message, public readonly int $status = 422, public readonly array $errors = [])
    {
        parent::__construct($message);
    }
}
