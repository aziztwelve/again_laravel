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

    /** Отправлен в банк, подтверждения ещё нет: деньги клиенту пока не вернулись. */
    public const STATUS_PENDING = 'pending';
    /** Подтверждён: деньги вернулись. Только такие возвраты идут в «Расчёты» и письмо клиенту. */
    public const STATUS_COMPLETED = 'completed';
    /** Банк отказал: деньги клиенту не вернулись, возврат можно повторить. */
    public const STATUS_DECLINED = 'declined';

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
        'status',
        'provider_refund_id',
        'user_id',
        'reason',
        'failure_reason',
        'status_checked_at',
        'provider_data',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'provider_data' => 'array',
        'status_checked_at' => 'datetime',
    ];

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function isDeclined(): bool
    {
        return $this->status === self::STATUS_DECLINED;
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
