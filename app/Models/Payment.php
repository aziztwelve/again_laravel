<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payment extends Model
{
    use HasFactory, SoftDeletes;

    const STATUS_PENDING = 'pending';
    const STATUS_COMPLETED = 'completed';
    const STATUS_FAILED = 'failed';
    const STATUS_REFUNDED = 'refunded';

    /** Обычная оплата заказа. */
    const KIND_PAYMENT = 'payment';
    /** Доплата остатка по уже оплаченному заказу. */
    const KIND_TOPUP = 'topup';

    protected $fillable = [
        'order_id',
        'provider',
        'kind',
        'amount',
        'currency',
        'status',
        'provider_payment_id',
        'provider_data',
        'error_message'
    ];

    /** Подписи для карточки заказа в админке (виджет «Платежи»). */
    protected $appends = ['provider_label', 'status_label', 'refund_label'];

    protected $casts = [
        'amount' => 'decimal:2',
        'provider_data' => 'array'
    ];

    public function getProviderLabelAttribute(): string
    {
        return match ($this->provider) {
            'robokassa' => 'Robokassa',
            'cloudpayment' => 'CloudPayments',
            'yandexpay' => 'Яндекс Пэй',
            'yookassa' => 'ЮKassa',
            default => (string) $this->provider,
        };
    }

    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'Ожидает оплаты',
            self::STATUS_COMPLETED => 'Оплачен',
            self::STATUS_FAILED => 'Не прошёл',
            self::STATUS_REFUNDED => 'Возвращён',
            default => (string) $this->status,
        };
    }

    /** Состояние возврата, если он был запрошен или найден (Robokassa отдаёт finished / processing / canceled). */
    public function getRefundLabelAttribute(): ?string
    {
        $label = data_get($this->provider_data, 'refund.label');

        if ($label !== null) {
            return match ($label) {
                'finished' => 'Возврат выполнен',
                'processing' => 'Возврат в обработке',
                'canceled' => 'Возврат отменён',
                default => 'Возврат: ' . $label,
            };
        }

        return $this->status === self::STATUS_REFUNDED ? 'Возврат выполнен' : null;
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(PaymentReceipt::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class);
    }

    /** Сколько денег по платежу уже вернули: только подтверждённые возвраты. */
    public function refundedAmount(): float
    {
        return round((float) $this->refunds()->where('status', PaymentRefund::STATUS_COMPLETED)->sum('amount'), 2);
    }

    /** Сколько отправлено в банк и ещё не подтверждено. */
    public function pendingRefundAmount(): float
    {
        return round((float) $this->refunds()->where('status', PaymentRefund::STATUS_PENDING)->sum('amount'), 2);
    }

    /** Вернулась вся сумма платежа (подтверждёнными возвратами). */
    public function isFullyRefunded(): bool
    {
        return round((float) $this->amount - $this->refundedAmount(), 2) <= 0.004;
    }

    /** Сколько ещё можно вернуть: сумма платежа минус вернувшееся и минус то, что банк ещё обрабатывает. */
    public function refundableAmount(): float
    {
        // «Возвращён» означает, что вернулась вся сумма (так помечали платежи и до учёта частичных возвратов).
        if ($this->status !== self::STATUS_COMPLETED) {
            return 0.0;
        }

        return max(0.0, round((float) $this->amount - $this->refundedAmount() - $this->pendingRefundAmount(), 2));
    }

    public function isTopup(): bool
    {
        return $this->kind === self::KIND_TOPUP;
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }

    public function isRefunded(): bool
    {
        return $this->status === self::STATUS_REFUNDED;
    }
} 