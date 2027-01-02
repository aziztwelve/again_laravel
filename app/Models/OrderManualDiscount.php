<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Разовая ручная скидка: принадлежит одному заказу и больше нигде не используется. */
class OrderManualDiscount extends Model
{
    public const TYPE_PERCENTAGE = 'percentage';
    public const TYPE_FIXED = 'fixed';

    protected $fillable = ['order_id', 'name', 'type', 'value', 'applied_amount', 'position', 'created_by'];

    protected $casts = [
        'value' => 'decimal:2',
        'applied_amount' => 'decimal:2',
        'position' => 'integer',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** «−10%» или «−500 ₽» для истории заказа. */
    public function valueLabel(): string
    {
        $value = rtrim(rtrim(number_format((float) $this->value, 2, ',', ' '), '0'), ',');

        return '−'.$value.($this->type === self::TYPE_PERCENTAGE ? '%' : ' ₽');
    }
}
