<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Отправление Почты России под заказ магазина. */
class PochtaShipment extends Model
{
    public const CREATED = 'created';

    public const IN_BATCH = 'in_batch';

    public const SHIPPED = 'shipped';

    /** Удалено из «Новых» кабинета Почты (вкладка «Удалённые»). Запись остаётся до повторного создания по заказу. */
    public const DELETED = 'deleted';

    protected $fillable = [
        'order_id', 'backlog_id', 'order_num', 'barcode', 'state', 'batch_name', 'mail_type', 'mail_category',
        'mass', 'declared_value', 'request', 'last_error', 'shipped_at', 'created_by',
    ];

    protected $casts = [
        'request' => 'array',
        'shipped_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(PochtaBatch::class, 'batch_name', 'name');
    }

    /** Действующие отправления: всё, кроме удалённых из Почты. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('state', '!=', self::DELETED);
    }

    /** Отправление ещё не в партии: его можно удалить из Почты. */
    public function isDeletable(): bool
    {
        return $this->state === self::CREATED;
    }
}
