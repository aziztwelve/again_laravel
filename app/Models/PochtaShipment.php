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

    /** Статусы Почты: разделы её кабинета в том же порядке, плюс «Вручены» (в кабинете такие уходят в архив). */
    public const POST_STATUSES = [
        'new' => 'Новые',
        'declaring' => 'На декларировании',
        'to_handover' => 'К сдаче',
        'not_accepted' => 'Не принятые',
        'in_transit' => 'В пути',
        'returning' => 'Возвраты',
        'delivered' => 'Вручены',
    ];

    /** Что известно о статусе из нашего действия, пока Почту ещё не спросили. */
    private const POST_STATUS_BY_STATE = [self::CREATED => 'new', self::IN_BATCH => 'to_handover', self::SHIPPED => 'in_transit'];

    protected static function booted(): void
    {
        static::saving(function (PochtaShipment $shipment) {
            if ($shipment->isDirty('state') && ! $shipment->isDirty('post_status') && isset(self::POST_STATUS_BY_STATE[$shipment->state])) {
                $shipment->post_status = self::POST_STATUS_BY_STATE[$shipment->state];
                if ($shipment->state === self::CREATED) {
                    $shipment->fill(['post_operation' => null, 'post_operation_at' => null, 'tracked_at' => null, 'tracking_finished_at' => null]);
                }
            }
        });
    }

    public function postStatusLabel(): string
    {
        return self::POST_STATUSES[$this->post_status] ?? (string) $this->post_status;
    }

    public function getPostStatusLabelAttribute(): string
    {
        return $this->postStatusLabel();
    }

    protected $fillable = [
        'post_status', 'post_operation', 'post_operation_at', 'tracked_at', 'tracking_finished_at',
        'order_id', 'backlog_id', 'order_num', 'barcode', 'state', 'batch_name', 'mail_type', 'mail_category',
        'mass', 'declared_value', 'request', 'last_error', 'shipped_at', 'created_by',
    ];

    protected $casts = [
        'request' => 'array',
        'shipped_at' => 'datetime',
        'post_operation_at' => 'datetime',
        'tracked_at' => 'datetime',
        'tracking_finished_at' => 'datetime',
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
