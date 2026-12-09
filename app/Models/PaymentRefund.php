<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Возврат денег по платежу (полный или частичный). Сумма возвратов платежа — сумма этих записей.
 */
class PaymentRefund extends Model
{
    public const SOURCE_API = 'api';
    public const SOURCE_WEBHOOK = 'webhook';
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_LEGACY = 'legacy';

    /** Возврат разницы после изменения суммы заказа: входит в «Расчёты». */
    public const KIND_BALANCE = 'balance';
    /** Компенсация клиенту без изменения суммы заказа (отгруженный заказ): в долг заказа не превращается. */
    public const KIND_COMPENSATION = 'compensation';

    protected $fillable = [
        'payment_id',
        'order_id',
        'amount',
        'source',
        'kind',
        'provider_refund_id',
        'user_id',
        'reason',
        'provider_data',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'provider_data' => 'array',
    ];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
