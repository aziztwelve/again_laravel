<?php

namespace App\Models;

use App\Models\Segments\Segment;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class PromoCode extends Model
{
    use HasFactory;
    use SoftDeletes;
    use \App\Models\Concerns\NormalizesInclusiveEndDate;
    use \App\Models\Concerns\SerializesWallClockDates;

    /** Поля, которые отдаются в JSON без часового пояса (см. SerializesWallClockDates). */
    protected array $wallClockDates = ['starts_at', 'expires_at'];

    public const CUSTOMER_TYPE_AUTHORIZED = 'authorized';
    public const CUSTOMER_TYPE_GUEST = 'guest';
    public const CUSTOMER_TYPE_ALL = 'all';
    public const CUSTOMER_TYPE_HIDDEN = 'hidden';

    /** Шаблон промокода акции «Красный конверт»: общий код, применять могут только привязанные клиенты. */
    public const TEMPLATE_RED_ENVELOPE = 'red_envelope';

    /** Название товара «Подарочный сертификат»: в сумму «заказ от N ₽» не входит. */
    public const GIFT_CARD_PRODUCT_NAME = 'Подарочный сертификат';

    // Константы для типов применения скидок
    const DISCOUNT_BEHAVIOR_REPLACE = 'replace'; // Заменяет скидку продукта
    const DISCOUNT_BEHAVIOR_STACK = 'stack';     // Добавляется поверх скидки
    const DISCOUNT_BEHAVIOR_SKIP = 'skip';       // Пропускает товары со скидкой

    protected $fillable = [
        'code',
        'image',
        'description',
        'discount_amount',
        'discount_type',
        'discount_behavior',
        'starts_at',
        'expires_at',
        'max_uses',
        'once_per_client',
        'min_order_amount',
        'times_used',
        'is_active',
        'customer_type',
        'applies_to_all_products',
        'applies_to_all_clients',
        'type',
        'template_type'
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'is_active' => 'boolean',
        'discount_amount' => 'decimal:2',
        'max_uses' => 'integer',
        'once_per_client' => 'boolean',
        'min_order_amount' => 'decimal:2',
        'times_used' => 'integer',
        'applies_to_all_products' => 'boolean',
        'applies_to_all_clients' => 'boolean',


    ];


    protected $appends = [
        'image_url',

        'is_unlimited',
        'expires_at_formatted',
        'starts_at_formatted',
    ];

    public function isValid()
    {
        $now = now();
        return $this->is_active &&
            $now->gte($this->starts_at) &&
            $now->lte($this->expires_at) &&
            ($this->max_uses === null || $this->times_used < $this->max_uses);
    }

    /** Общий код акции «Красный конверт»: без привязки к клиенту не применяется никем. */
    public function isRedEnvelope(): bool
    {
        return $this->template_type === self::TEMPLATE_RED_ENVELOPE;
    }

    /** Клиент привязан к промокоду (promo_code_client): так акция «Красный конверт» выдаёт сертификат. */
    public function isLinkedToClient(?int $clientId): bool
    {
        return $clientId !== null && $this->clients()->where('client_id', $clientId)->exists();
    }

    /**
     * Сколько рублей товаров не хватает до минимальной суммы заказа промокода (0 — условие выполнено или не задано).
     *
     * @param  float  $itemsAmount  товары заказа после товарных скидок, до этого промокода, без доставки
     */
    public function minOrderShortfall(float $itemsAmount): float
    {
        $min = (float) $this->min_order_amount;

        return $min > 0 ? max(0.0, round($min - $itemsAmount, 2)) : 0.0;
    }

    public function isAvailableForCustomerType(?string $customerType): bool
    {
        $target = $this->customer_type ?: self::CUSTOMER_TYPE_ALL;

        // Скрытый код не показывается в списках, но применяется везде, где его ввели
        // (чекаут сайта и заказ в админке), для гостей и авторизованных.
        if ($target === self::CUSTOMER_TYPE_HIDDEN) {
            return true;
        }

        return $target === self::CUSTOMER_TYPE_ALL || $target === $customerType;
    }

    /**
     * Алиас times_uses → times_used для обратной совместимости
     * (исторически в коде встречаются обе формы; реальная колонка БД — times_used).
     */
    public function getTimesUsesAttribute()
    {
        return $this->attributes['times_used'] ?? 0;
    }

    public function setTimesUsesAttribute($value): void
    {
        $this->attributes['times_used'] = $value;
    }

    /**
     * Связь с использованиями промокода
     */
    public function usages()
    {
        return $this->hasMany(PromoCodeUsage::class);
    }

    public function clients()
    {
        return $this->belongsToMany(Client::class, 'promo_code_client');
    }

    public function products()
    {
        return $this->belongsToMany(Product::class, 'promo_code_product');
    }

    public function getImageUrlAttribute(): ?string
    {
        if (!$this->image) {
            return null;
        }

        $path = ltrim(preg_replace('#^storage/#', '', $this->image), '/');

        if (!Storage::disk('public')->exists($path)) {
            return null;
        }

        return Storage::disk('public')->url($path);
    }


    public function isAvailable()
    {
        if (!$this->is_active) {
            return false;
        }

        if ($this->expires_at && $this->expires_at->isPast()) {
            return false;
        }

        if ($this->starts_at && $this->starts_at->isFuture()) {
            return false;
        }

        if ($this->max_uses && $this->times_uses >= $this->max_uses) {
            return false;
        }

        return true;
    }

    public function isAvailableForClient($clientId)
    {
        try {
            if (!$this->isAvailable()) {
                return false;
            }

            if (! $this->isOpenToClientBySegments($clientId)) {
                return false;
            }

            // Сертификат «Красного конверта» применяет только тот, кому его выдали.
            if ($this->isRedEnvelope()) {
                return $this->isLinkedToClient((int) $clientId);
            }

            // Если промокод привязан к конкретным клиентам
            if ($this->clients()->exists()) {
                $exists = $this->clients()->where('client_id', $clientId)->exists();
                return $exists;
            }

            // Если промокод уже использован этим клиентом
            if ($this->usages()->where('client_id', $clientId)->exists()) {
                return false;
            }

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function isApplicableToProduct($productId): bool
    {
        // Промокод применим ко всем товарам, если type='all' ИЛИ
        // applies_to_all_products=true. Эти два поля исторически дублируют
        // друг друга (type добавлен позже миграцией 2025_09_25), и в legacy
        // данных может быть выставлено только одно из них. Канонический
        // чек используется в OrderValidationService::isPromoApplicableToProduct,
        // PromoCodeService и PromoCodeValidationService — здесь делаем так же,
        // чтобы пересчёт скидок (OrderDiscountService) согласовывался с
        // первичной привязкой промо.
        if ($this->type === 'all' || $this->applies_to_all_products) {
            return true;
        }

        return $this->products()->where('product_id', $productId)->exists();
    }

    /**
     * Проверить, можно ли применить промокод к товару с учетом существующих скидок
     */
    public function canApplyToProductWithDiscount($hasDiscount): bool
    {
        // Если у товара нет скидки, промокод всегда применим
        if (!$hasDiscount) {
            return true;
        }

        // Если поведение = skip, не применяем к товарам со скидкой
        if ($this->discount_behavior === self::DISCOUNT_BEHAVIOR_SKIP) {
            return false;
        }

        // Для replace и stack - применяем
        return true;
    }

    /**
     * Рассчитать итоговую цену с учетом промокода и существующей скидки
     *
     * @param float $originalPrice - оригинальная цена товара
     * @param float $currentPrice - текущая цена (возможно со скидкой)
     * @param bool $hasDiscount - есть ли у товара скидка
     * @return array ['final_price' => float, 'promo_discount' => float]
     */
    public function calculateFinalPrice($originalPrice, $currentPrice, $hasDiscount = false): array
    {
        // Если у товара нет скидки, применяем промокод к оригинальной цене
        if (!$hasDiscount) {
            $promoDiscount = $this->calculateDiscount($originalPrice);
            return [
                'final_price' => max(0, $originalPrice - $promoDiscount),
                'promo_discount' => $promoDiscount,
            ];
        }

        // Если есть скидка, поведение зависит от discount_behavior
        switch ($this->discount_behavior) {
            case self::DISCOUNT_BEHAVIOR_REPLACE:
                // Заменяем скидку продукта, применяем промокод к оригинальной цене
                $promoDiscount = $this->calculateDiscount($originalPrice);
                return [
                    'final_price' => max(0, $originalPrice - $promoDiscount),
                    'promo_discount' => $promoDiscount,
                ];

            case self::DISCOUNT_BEHAVIOR_STACK:
                // Применяем промокод поверх текущей цены со скидкой
                $promoDiscount = $this->calculateDiscount($currentPrice);
                return [
                    'final_price' => max(0, $currentPrice - $promoDiscount),
                    'promo_discount' => $promoDiscount,
                ];

            case self::DISCOUNT_BEHAVIOR_SKIP:
                // Не применяем промокод, возвращаем текущую цену
                return [
                    'final_price' => $currentPrice,
                    'promo_discount' => 0,
                ];

            default:
                // По умолчанию применяем к текущей цене
                $promoDiscount = $this->calculateDiscount($currentPrice);
                return [
                    'final_price' => max(0, $currentPrice - $promoDiscount),
                    'promo_discount' => $promoDiscount,
                ];
        }
    }

    /**
     * Фиксированный промокод даёт скидку на ВЕСЬ заказ, а не на каждую позицию.
     * Метод распределяет номинал по позициям пропорционально их стоимости.
     *
     * @param  array<int|string, array{base_unit: float, quantity: int}>  $lines
     *         позиции, к которым применим промокод: цена одной штуки, к которой
     *         применяется промокод (после товарной скидки при stack, оригинал при replace),
     *         и количество
     * @return array<int|string, float> скидка на ОДНУ штуку по ключам позиций.
     *         Считается в копейках: сумма скидок не превышает номинал промокода и
     *         стоимость самих позиций, и при этом равна номиналу, когда это возможно.
     *
     *         Доли каждой позиции округляются вниз, а недостающие копейки добавляются
     *         позициям с наибольшим остатком (метод наибольших остатков). Раньше остатки
     *         терялись: промокод на 12 024 ₽ давал скидку 12 023,96 ₽ (заказ 40958).
     *         У позиции с количеством больше 1 скидка на штуку одна и та же, поэтому
     *         копейка ей достаётся сразу на все штуки; если оставшихся копеек на это
     *         не хватает, добавка идёт другим позициям.
     */
    public function allocateFixedDiscount(array $lines): array
    {
        $totalCents = 0;
        $lineCents = [];
        $quantity = [];
        $baseCents = [];
        foreach ($lines as $key => $line) {
            $quantity[$key] = max(1, (int) ($line['quantity'] ?? 1));
            $baseCents[$key] = (int) round(((float) $line['base_unit']) * 100);
            $lineCents[$key] = $baseCents[$key] * $quantity[$key];
            $totalCents += $lineCents[$key];
        }

        $result = [];
        if ($totalCents <= 0) {
            foreach ($lines as $key => $line) {
                $result[$key] = 0.0;
            }

            return $result;
        }

        $budgetCents = min((int) round(((float) $this->discount_amount) * 100), $totalCents);

        // 1. Доля каждой позиции с округлением вниз; запоминаем, сколько от неё «не добрали».
        $unitCents = [];
        $remainder = [];
        $allocated = 0;
        foreach ($lines as $key => $line) {
            $ideal = $budgetCents * $lineCents[$key]; // доля в копейках, умноженная на $totalCents
            $unitCents[$key] = min(intdiv(intdiv($ideal, $totalCents), $quantity[$key]), $baseCents[$key]);
            $remainder[$key] = $ideal - $unitCents[$key] * $quantity[$key] * $totalCents;
            $allocated += $unitCents[$key] * $quantity[$key];
        }

        // 2. Недостающие копейки — позициям с наибольшим остатком (при равных — в порядке позиций).
        $leftover = $budgetCents - $allocated;
        $order = array_keys($lines);
        usort($order, fn ($a, $b) => $remainder[$b] <=> $remainder[$a]);

        do {
            $progress = false;
            foreach ($order as $key) {
                if ($leftover <= 0) {
                    break;
                }
                if ($quantity[$key] <= $leftover && $unitCents[$key] < $baseCents[$key]) {
                    $unitCents[$key]++;
                    $leftover -= $quantity[$key];
                    $progress = true;
                }
            }
        } while ($leftover > 0 && $progress);

        foreach ($lines as $key => $line) {
            $result[$key] = (float) ($unitCents[$key] / 100);
        }

        return $result;
    }

    /**
     * Рассчитать размер скидки
     */
    public function calculateDiscount($amount)
    {
        if ($this->discount_type === 'percentage') {
            return $amount * ($this->discount_amount / 100);
        }

        return min($this->discount_amount, $amount);
    }


    /**
     * Сегменты, к которым привязан промокод
     */
    public function segments(): BelongsToMany
    {
        return $this->belongsToMany(Segment::class, 'promo_code_segment')
            ->withPivot('auto_apply')
            ->withTimestamps();
    }

    /**
     * Промокод с сегментами доступен только клиенту из активного сегмента (так же, как у акций).
     * Без сегментов ограничения нет. Гость в сегмент попасть не может. Признак «Ко всем клиентам»
     * сегмент не перекрывает.
     */
    public function isOpenToClientBySegments(?int $clientId): bool
    {
        if (! $this->segments()->exists()) {
            return true;
        }

        if ($clientId === null) {
            return false;
        }

        return $this->segments()
            ->where('segments.is_active', true)
            ->whereHas('clients', fn ($clients) => $clients->where('clients.id', $clientId))
            ->exists();
    }

    /** Та же проверка для выборок: промокоды без сегментов или с сегментом, где клиент состоит. */
    public function scopeOpenToClientBySegments($query, ?int $clientId)
    {
        return $query->where(function ($query) use ($clientId) {
            $query->whereDoesntHave('segments');
            if ($clientId !== null) {
                $query->orWhereHas('segments', function ($segments) use ($clientId) {
                    $segments->where('segments.is_active', true)
                        ->whereHas('clients', fn ($clients) => $clients->where('clients.id', $clientId));
                });
            }
        });
    }

    /**
     * Проверить, привязан ли промокод к сегменту
     */
    public function isAttachedToSegment(int $segmentId): bool
    {
        return $this->segments()->where('segment_id', $segmentId)->exists();
    }

    /**
     * Получить всех клиентов из сегментов, к которым привязан промокод
     */
    public function getSegmentClients()
    {
        return Client::whereHas('segments', function ($query) {
            $query->whereIn('segment_id', $this->segments->pluck('id'));
        })->get();
    }

    public function getIsUnlimitedAttribute(): bool
    {
        return $this->expires_at === null;
    }

    public function getExpiresAtFormattedAttribute(): string
    {
        return $this->expires_at ? $this->expires_at->format('d.m.Y') : 'Бессрочно';
    }

    public function getStartsAtFormattedAttribute(): string
    {
        return $this->starts_at ? $this->starts_at->format('d.m.Y') : 'Сразу';
    }

    /**
     * Дата окончания без времени действует включительно: 00:00:00 превращается в 23:59:59 этого дня.
     */
    public function setExpiresAtAttribute($value): void
    {
        $this->attributes['expires_at'] = $this->inclusiveEndDate($value);
    }
}
