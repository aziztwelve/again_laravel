<?php

namespace App\Models;

use App\Models\Concerns\NormalizesInclusiveEndDate;
use App\Models\Concerns\SerializesWallClockDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Акция «Красный конверт»: за оплаченный заказ от min_order_amount в период акции клиент получает
 * случайный подарок (общий промокод конверта). См. docs/tasks/red-envelope.md.
 */
class RedEnvelope extends Model
{
    use NormalizesInclusiveEndDate;
    use SerializesWallClockDates;
    use SoftDeletes;

    /** Не больше стольких подарков в одном конверте. */
    public const MAX_GIFTS = 10;

    /** Даты в JSON без часового пояса (см. SerializesWallClockDates). */
    protected array $wallClockDates = ['starts_at', 'ends_at'];

    protected $fillable = [
        'name',
        'description',
        'starts_at',
        'ends_at',
        'paid_grace_minutes',
        'is_active',
        'min_order_amount',
        'email_link_url',
        'email_button_label',
        'email_prize_text',
        'email_footnote',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'is_active' => 'boolean',
        'min_order_amount' => 'decimal:2',
        'paid_grace_minutes' => 'integer',
    ];

    public function gifts(): HasMany
    {
        return $this->hasMany(RedEnvelopeGift::class)->orderBy('id');
    }

    public function issues(): HasMany
    {
        return $this->hasMany(RedEnvelopeIssue::class);
    }

    /** Дата окончания без времени действует включительно: 00:00:00 становится 23:59:59 этого дня. */
    public function setEndsAtAttribute($value): void
    {
        $this->attributes['ends_at'] = $this->inclusiveEndDate($value);
    }

    /**
     * Подходит ли заказ под период акции: оформлен не раньше начала, оплата подтверждена не позже конца
     * плюс запас. paid_at — момент подтверждения платежа системой (вебхук или сверка), а не оплаты клиентом,
     * поэтому без запаса платёж в 23:58 с задержкой вебхука выпал бы из акции.
     */
    public function coversOrder(Order $order): bool
    {
        $createdAt = $order->created_at;
        if ($this->starts_at && ($createdAt === null || $createdAt->lt($this->starts_at))) {
            return false;
        }

        if ($this->ends_at) {
            $paidAt = $order->paid_at ?? now();
            if ($paidAt->gt($this->ends_at->copy()->addMinutes((int) $this->paid_grace_minutes))) {
                return false;
            }
        }

        return true;
    }
}
