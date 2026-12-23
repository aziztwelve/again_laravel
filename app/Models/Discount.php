<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Discount extends Model
{
    use SoftDeletes;
    use \App\Models\Concerns\NormalizesInclusiveEndDate;
    use \App\Models\Concerns\SerializesWallClockDates;

    /** Поля, которые отдаются в JSON без часового пояса (см. SerializesWallClockDates). */
    protected array $wallClockDates = ['starts_at', 'ends_at'];

    public const CUSTOMER_TYPE_AUTHORIZED = 'authorized';
    public const CUSTOMER_TYPE_GUEST = 'guest';
    public const CUSTOMER_TYPE_ALL = 'all';
    /** Скрытая: не применяется автоматически и не видна на витрине, менеджер добавляет её в заказ вручную. */
    public const CUSTOMER_TYPE_HIDDEN = 'hidden';

    protected $guarded = ['id'];

    protected $casts = [
        'conditions' => 'json',
        'is_active' => 'boolean',
        'is_manually_disabled' => 'boolean',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'value' => 'decimal:2'
    ];

    public function isAvailableForCustomerType(?string $customerType): bool
    {
        $target = $this->customer_type ?: self::CUSTOMER_TYPE_ALL;

        if ($target === self::CUSTOMER_TYPE_HIDDEN) {
            return false;
        }

        return $target === self::CUSTOMER_TYPE_ALL || $target === $customerType;
    }

    public function products()
    {
        return $this->morphedByMany(Product::class, 'discountable');
    }

    public function productVariants()
    {
        return $this->morphedByMany(ProductVariant::class, 'discountable');
    }

    public function isValid(): bool
    {
        return $this->is_active
            && (!$this->starts_at || $this->starts_at->isPast())
            && (!$this->ends_at || $this->ends_at->isFuture());
    }

    /** Действует для покупателей прямо сейчас: включена, в пределах срока и не скрыта. */
    public function isActingNow(): bool
    {
        return $this->isValid() && $this->customer_type !== self::CUSTOMER_TYPE_HIDDEN;
    }

    /**
     * Скидки, которые действуют для покупателей прямо сейчас: включены, в пределах срока и не скрыты.
     *
     * Товар может быть привязан к нескольким скидкам (выключенная и будущая товары у действующей не забирают),
     * поэтому порядок важен: первой идёт та, что началась позже. Запланированная скидка в своё время перекрывает
     * обычную, а после окончания обычная возвращается сама.
     */
    public function scopeActiveNow(Builder $query): void
    {
        $now = now();

        $query->where('discounts.is_active', true)
            ->where(fn ($q) => $q->whereNull('discounts.starts_at')->orWhere('discounts.starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('discounts.ends_at')->orWhere('discounts.ends_at', '>=', $now))
            ->where(fn ($q) => $q->whereNull('discounts.customer_type')
                ->orWhere('discounts.customer_type', '!=', self::CUSTOMER_TYPE_HIDDEN))
            ->orderByDesc('discounts.starts_at');
    }

    public function categories()
    {
        return $this->morphedByMany(Category::class, 'discountable');
    }


    public function getIsUnlimitedAttribute(): bool
    {
        return $this->ends_at === null;
    }

    public function getEndsAtFormattedAttribute(): ?string
    {
        if ($this->ends_at === null) {
            return 'Бессрочно';
        }
        return $this->ends_at->format('d.m.Y');
    }

    /**
     * Дата окончания без времени действует включительно: 00:00:00 превращается в 23:59:59 этого дня.
     */
    public function setEndsAtAttribute($value): void
    {
        $this->attributes['ends_at'] = $this->inclusiveEndDate($value);
    }
}
