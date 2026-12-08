<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Заказ, убранный менеджером из списка «Заказы» модуля отправки Почты России. */
class PochtaHiddenOrder extends Model
{
    protected $fillable = ['order_id', 'hidden_by'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
