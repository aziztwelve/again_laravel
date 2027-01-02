<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\GiftCard\GiftCard;
use App\Services\Notifications\OrderMessageText;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class Order extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Значения по умолчанию для новых заказов.
     *
     * Чек пробивается по умолчанию; «Чек не пробивать» менеджер ставит в заказе вручную
     * (до 16.11.2026 по умолчанию было «не пробивать»).
     */
    protected $attributes = [
        'no_receipt' => false,
    ];

    protected $fillable = [
        'order_number',
        'view_token',
        'order_page_opened_at',
        'payment_interface_started_at',
        'reservation_expires_at',
        // Ключ повторной отправки публичного checkout-запроса.
        'checkout_idempotency_key',
        'client_id',
        'lead_id',
        'status',
        'payment_status',
        'total_amount',
        'total_amount_original',
        'discount_amount',
        'total_promo_discount',
        'total_items_discount',
        'promo_code_id',
        'applied_discount_id',
        'promotion_id',
        'payment_method',
        'payment_provider',
        'payment_id',
        'paid_at',
        'topup_requested_at',
        'topup_requested_by',
        'source',
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_content',
        'utm_term',
        'utm_link_id',
        // Канал перехода (App\Enums\TrafficChannel), подканал и сайт-источник.
        'traffic_channel',
        'traffic_subchannel',
        'referrer_domain',
        'cart_id',
        'ip_address',
        'user_agent',
        'notes',
        // Внутренний комментарий продавца/менеджера (не виден покупателю).
        'seller_comment',
        // Email покупателя (для гостевых заказов, когда нет client_id).
        // Для авторизованных клиентов email берётся из связанной модели Client.
        'email',

        'delivery_method_id',
        'delivery_zone_id',
        'delivery_address',
        'delivery_cost',
        // Бесплатная доставка: правило, обнулившее стоимость, и исходная цена
        // тарифа до обнуления (см. docs/tasks/free-shipping.md).
        'free_shipping_rule_id',
        'delivery_cost_original',
        // Платная доставка по решению менеджера: правила бесплатной доставки не применяются.
        'delivery_cost_manual',
        'delivery_data',
        'delivery_comment',
        'delivery_target_id',
        'delivery_date',

        'gift_card_id',
        'gift_card_amount',

        // Поля под легаси-импорт InSales
        'assigned_user_id',
        'tracking_number',
        'bonuses_credited',
        'bonuses_used',
        'no_receipt',
        'export_country',
        'utm_source_first',
        'referrer_first',
        'referrer_last',
        'landing_first',
        'landing_last',
        'legacy_meta',
        'legacy_delivery_method',

        // Синхронизация с МойСклад (см. App\Jobs\SyncOrderToMoySkladJob)
        'moysklad_order_uuid',
        'moysklad_synced_at',
        'moysklad_demand_uuid',
        'moysklad_paymentin_uuid',
    ];

    protected $casts = [
        'status' => OrderStatus::class,
        'payment_status' => PaymentStatus::class,
        'total_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'paid_at' => 'datetime',
        'topup_requested_at' => 'datetime',
        'order_page_opened_at' => 'datetime',
        'payment_interface_started_at' => 'datetime',
        'reservation_expires_at' => 'datetime',
        'delivery_date' => 'datetime',
        'delivery_data' => 'array',
        'delivery_cost_original' => 'decimal:2',
        'delivery_cost_manual' => 'boolean',

        'gift_card_amount' => 'decimal:2',

        'created_at' => 'datetime',
        'moysklad_synced_at' => 'datetime',

        // Легаси-импорт
        'bonuses_credited' => 'decimal:2',
        'bonuses_used' => 'decimal:2',
        'no_receipt' => 'boolean',
        'legacy_meta' => 'array',
    ];

    public function address(): HasOne
    {
        return $this->hasOne(OrderAddress::class);
    }

    public function shipment(): HasOne
    {
        return $this->hasOne(Shipment::class);
    }

    public function yandexOrder(): HasOne
    {
        return $this->hasOne(YandexOrder::class);
    }

    public function cdekOrder(): HasOne
    {
        return $this->hasOne(CdekOrder::class);
    }

    /**
     * Трек-номер, который видит покупатель (личный кабинет, страница заказа): вписанный в заказ,
     * а если его нет, номер заявки СДЭК. Номер СДЭК лежит только в cdek_orders, поэтому раньше у всех
     * заказов СДЭК покупатель видел «Пока не присвоен». В orders.tracking_number его не пишем: смена
     * этого поля запускает полную выгрузку заказа в МойСклад.
     */
    public function customerTrackingNumber(): ?string
    {
        if (filled($this->tracking_number)) {
            return (string) $this->tracking_number;
        }

        $cdekNumber = $this->cdekOrder?->cdek_number;
        if (filled($cdekNumber)) {
            return (string) $cdekNumber;
        }

        // Заказ Почтой России: трек из отдельного поля «Трек-номер Почта России».
        $postNumber = data_get($this->legacy_meta, 'russian_post_tracking_number') ?? data_get($this->legacy_meta, 'russian_post_track');
        $code = filled($postNumber) ? (string) $this->deliveryMethod?->code : '';

        return str_starts_with($code, 'russian_post') || str_starts_with($code, 'international') ? trim((string) $postNumber) : null;
    }

    /**
     * Срок доставки, который покупатель выбрал при оформлении: у СДЭК и Почты дни («5–6 дней»), у Яндекса
     * интервал выбранного тарифа. Один источник для админки, личного кабинета и страницы заказа.
     * orders.delivery_date сюда не годится: это ближайший рабочий день, который сервер ставит каждому заказу.
     *
     * @return array{days: ?string, interval: ?array{from: string, to: string}}
     */
    public function deliveryTerm(): array
    {
        $data = is_array($this->delivery_data) ? $this->delivery_data : [];
        $provider = (string) ($data['provider'] ?? '');
        $code = (string) $this->deliveryMethod?->code;
        $carrier = match (true) {
            str_starts_with($code, 'cdek') => 'cdek',
            str_starts_with($code, 'yandex') => 'yandex',
            str_starts_with($code, 'russian_post'), str_starts_with($code, 'international') => 'pochta',
            default => $provider,
        };
        // Менеджер сменил службу: в данных доставки остаётся срок прежней, показывать его нельзя.
        if ($provider === '' || $carrier !== $provider) {
            return ['days' => null, 'interval' => null];
        }

        $from = data_get($data, 'delivery_interval.from');
        $to = data_get($data, 'delivery_interval.to');

        return [
            'days' => $provider === 'yandex' ? null : OrderMessageText::period($data['period'] ?? null),
            'interval' => $provider === 'yandex' && is_string($from) && $from !== '' && is_string($to) && $to !== ''
                ? ['from' => $from, 'to' => $to]
                : null,
        ];
    }

    public function deliveryTarget()
    {
        return $this->belongsTo(DeliveryTarget::class, 'delivery_target_id');
    }

    /**
     * Правило, по которому доставка стала бесплатной
     * (см. docs/tasks/free-shipping.md). NULL — доставка платная.
     */
    public function freeShippingRule(): BelongsTo
    {
        return $this->belongsTo(FreeShippingRule::class);
    }

    public function getDeliveryAddressAttribute($value): ?array
    {
        $fallbackValue = $this->normalizeDeliveryAddressValue($value);

        if ($this->relationLoaded('address')) {
            return $this->address
                ? $this->formatDeliveryAddressPayload($this->address)
                : $fallbackValue;
        }

        $address = $this->address()->first();

        if ($address) {
            return $this->formatDeliveryAddressPayload($address);
        }

        return $fallbackValue;
    }

    private function normalizeDeliveryAddressValue($value): ?array
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $decodedValue = json_decode($value, true);

        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decodedValue)) {
            return [
                'country' => null,
                'region' => null,
                'city' => null,
                'postal_code' => null,
                'address' => $value,
                'entrance' => null,
                'floor' => null,
                'delivery_comment' => null,
                'delivery_date' => null,
                'buyer_comment' => null,
            ];
        }

        return [
            'country' => $decodedValue['country'] ?? null,
            'region' => $decodedValue['region'] ?? null,
            'city' => $decodedValue['city'] ?? null,
            'postal_code' => $decodedValue['postal_code'] ?? null,
            'address' => $decodedValue['address'] ?? $decodedValue['full_address'] ?? null,
            'entrance' => $decodedValue['entrance'] ?? null,
            'floor' => $decodedValue['floor'] ?? null,
            'delivery_comment' => $decodedValue['delivery_comment'] ?? null,
            'delivery_date' => $decodedValue['delivery_date'] ?? null,
            'buyer_comment' => $decodedValue['buyer_comment'] ?? null,
        ];
    }

    private function formatDeliveryAddressPayload(OrderAddress $address): array
    {
        return [
            'country' => $address->country,
            'region' => $address->region,
            'city' => $address->city,
            'postal_code' => $address->postal_code,
            'address' => $address->address,
            'entrance' => $address->entrance,
            'floor' => $address->floor,
            'delivery_comment' => $address->delivery_comment,
            'delivery_date' => $address->delivery_date?->format('Y-m-d H:i:s'),
            'buyer_comment' => $address->buyer_comment,
            // Получатель хранится здесь же — отдаём фронту как часть delivery_address,
            // а также отдельным полем 'recipient' через accessor ниже.
            'recipient_first_name' => $address->recipient_first_name,
            'recipient_last_name' => $address->recipient_last_name,
            'recipient_middle_name' => $address->recipient_middle_name,
            'recipient_phone' => $address->recipient_phone,
        ];
    }

    public function deliveryMethod(): BelongsTo
    {
        return $this->belongsTo(DeliveryMethod::class, 'delivery_method_id');
    }

    public function deliveryZone()
    {
        return $this->belongsTo(DeliveryZone::class, 'delivery_zone_id');
    }

    public function deliveryDate(): HasOne
    {
        return $this->hasOne(DeliveryDate::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * Менеджер, прикреплённый к заказу (пользователь из admin-панели).
     */
    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'assigned_user_id');
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }

    public function utmLink(): BelongsTo
    {
        return $this->belongsTo(UtmLink::class, 'utm_link_id');
    }

    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class);
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function tasks()
    {
        return $this->hasMany(Task::class);
    }

    public function history()
    {
        return $this->hasMany(OrderHistory::class);
    }

    public function payments()
    {
        return $this->hasMany(OrderPayment::class);
    }

    public function payment()
    {
        return $this->hasOne(OrderPayment::class);
    }

    public function promoCode()
    {
        return $this->belongsTo(PromoCode::class);
    }

    /**
     * «Ручная» скидка, применённая админом к заказу через кнопку «Скидка».
     * NULL означает что никакой ручной скидки нет (только авто-скидки от привязки).
     *
     * @deprecated 2026-05-22 — заказ может иметь несколько ручных скидок.
     *   Используйте {@see appliedDiscounts()}; колонка `applied_discount_id`
     *   сохраняется для обратной совместимости и хранит первую (или последнюю
     *   в зависимости от логики) скидку из pivot-а.
     */
    public function appliedDiscount(): BelongsTo
    {
        return $this->belongsTo(Discount::class, 'applied_discount_id');
    }

    /**
     * Все ручные скидки, применённые к заказу администратором.
     * Стекаются поверх авто-скидок (Product↔Discount); промокод применяется
     * поверх результата согласно своему `discount_behavior`.
     *
     * pivot.applied_amount — суммарная сумма скидки по этому заказу
     * (для UI/истории; источник истины для цен — order_items.price/discount).
     */
    public function appliedDiscounts(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Discount::class, 'order_applied_discounts')
            ->withPivot(['applied_amount', 'position'])
            ->withTimestamps()
            ->orderBy('order_applied_discounts.position');
    }

    /** Разовые ручные скидки: заданы менеджером прямо в этом заказе (см. OrderManualDiscountService). */
    public function manualDiscounts(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(OrderManualDiscount::class)->orderBy('position')->orderBy('id');
    }

    public function promotion()
    {
        return $this->belongsTo(Promotion::class);
    }

    public function updatePaymentStatus(PaymentStatus|string $status, ?string $paymentId = null)
    {
        if (is_string($status)) {
            $status = PaymentStatus::from($status);
        }

        $this->payment_status = $status;

        if ($status === PaymentStatus::PAID) {
            $this->paid_at = now();
            $this->payment_id = $paymentId;
        }

        $this->save();

        // Записываем в историю
        $this->history()->create([
            'action' => 'updated',
            'status' => $this->status instanceof \BackedEnum ? $this->status->value : (string) $this->status,
            'payment_status' => $status->value,
            'description' => "Статус оплаты изменён на '{$status->label()}'",
            'comment' => "Статус оплаты изменен на: {$status->label()}",
            'user_id' => auth()->id(),
        ]);
    }

    public function isPaid(): bool
    {
        return $this->payment_status === PaymentStatus::PAID;
    }

    public function canBePaid(): bool
    {
        // Отменённый заказ: деньги вернулись на сертификат, и доплата одного остатка отдала бы товар почти даром.
        if ($this->status === OrderStatus::CANCELLED && $this->hasGiftCard()) {
            return false;
        }

        return in_array($this->payment_status, [
            PaymentStatus::PENDING,
            PaymentStatus::FAILED,
        ]);
    }

    /**
     * Открыта ли доплата: заказ оплачен, менеджер отправил клиенту ссылку и по «Расчётам» ещё есть долг.
     * Без метки менеджера оплатить оплаченный заказ нельзя.
     */
    public function isTopupOpen(): bool
    {
        if ($this->payment_status !== PaymentStatus::PAID || $this->topup_requested_at === null) {
            return false;
        }
        if (in_array($this->status, [OrderStatus::CANCELLED, OrderStatus::RETURN_PAYMENT], true)) {
            return false;
        }

        return app(\App\Services\Order\OrderPaymentBalance::class)->amountDue($this) >= 0.01;
    }

    /** Можно ли принять онлайн-платёж: обычная оплата (не оплачен или ошибка) или открытая доплата. */
    public function canAcceptPayment(): bool
    {
        return $this->canBePaid() || $this->isTopupOpen();
    }

    /** Сумма следующего платежа: остаток при доплате, иначе полная сумма заказа. */
    public function amountToPay(): float
    {
        return $this->isTopupOpen()
            ? app(\App\Services\Order\OrderPaymentBalance::class)->amountDue($this)
            : round((float) $this->total_amount, 2);
    }

    /** Вид нового платежа: доплата, если заказ уже оплачен. */
    public function nextPaymentKind(): string
    {
        return $this->isTopupOpen() ? Payment::KIND_TOPUP : Payment::KIND_PAYMENT;
    }

    public function updateTotalAmount(): void
    {
        // item.price всегда хранит финальную цену (после всех скидок и промокода).
        // Поэтому total = sum(qty * price) + delivery - gift_card.
        // promo_discount и items_discount уже учтены в item.price — не вычитаем повторно.
        $itemsTotal = $this->items()->where('is_gift', false)->sum(DB::raw('quantity * price'));
        $delivery   = (float) ($this->delivery_cost ?? 0);
        $giftCard   = (float) ($this->gift_card_amount ?? 0);

        $this->total_amount = max(0, $itemsTotal + $delivery - $giftCard);
        $this->save();
    }

    /**
     * Подарочная карта, использованная в заказе
     */
    public function giftCard(): BelongsTo
    {
        return $this->belongsTo(GiftCard::class);
    }

    /**
     * Проверка: использовалась ли подарочная карта
     */
    public function hasGiftCard(): bool
    {
        return ! is_null($this->gift_card_id) && $this->gift_card_amount > 0;
    }

    /** Значение payment_id у заказа, который целиком оплачен сертификатом: платежа в кассе у него нет. */
    public const PAID_BY_GIFT_CARD = 'gift_card';

    /** Сертификат покрыл весь заказ вместе с доставкой: доплачивать нечего. */
    public function isCoveredByGiftCard(): bool
    {
        return $this->hasGiftCard() && (float) $this->total_amount <= 0;
    }

    /**
     * Заказ, целиком покрытый сертификатом, считается оплаченным: касса нулевую сумму не принимает, и без
     * этого он висел бы неоплаченным до автоотмены. Возвращает true, если заказ стал оплаченным сейчас.
     */
    public function settleByGiftCard(): bool
    {
        if (! $this->isCoveredByGiftCard() || $this->status === OrderStatus::CANCELLED || ! $this->canBePaid()) {
            return false;
        }

        // Оплатой считаем только деньги, которые действительно списаны с карты.
        if (! app(\App\Services\GiftCard\GiftCardService::class)->holdForOrder($this)) {
            return false;
        }

        $this->updatePaymentStatus(PaymentStatus::PAID, self::PAID_BY_GIFT_CARD);

        return true;
    }

    /**
     * Получить итоговую сумму с учетом подарочной карты
     */
    public function getTotalWithGiftCard(): float
    {
        return max(0, $this->total_amount - $this->gift_card_amount);
    }
}
