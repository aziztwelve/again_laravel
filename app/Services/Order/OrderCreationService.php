<?php

namespace App\Services\Order;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Cart;
use App\Models\DeliveryMethod;
use App\Models\GiftCard\GiftCard;
use App\Models\Order;
use App\Models\Promotion;
use App\Models\PromoCode;
use App\Models\UtmLink;
use App\Services\GiftCard\GiftCardService;
use App\Services\Promotion\PromotionService;
use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class OrderCreationService
{
    public function __construct(
        protected GiftCardService $giftCardService,
        protected PromotionService $promotionService,
        protected OrderHistoryService $historyService
    ) {}

    /**
     * Создать заказ из валидированных данных
     *
     * @param  array  $orderData  Данные заказа
     * @param  int|null  $clientId  ID клиента; NULL для гостевого заказа
     * @return Order Созданный заказ
     */
    public function createOrder(array $orderData, ?int $clientId = null, ?string $recoveryCartToken = null): Order
    {
        $selectedCart = null;
        if (! empty($orderData['cart_id'])) {
            // Под общей транзакцией создания заказа блокируем выбранную корзину:
            // повторное сохранение формы не оформляет её второй раз.
            $selectedCart = Cart::query()->whereKey($orderData['cart_id'])->lockForUpdate()->first();
            if (! $selectedCart || ! $selectedCart->client_id
                || (int) $selectedCart->client_id !== (int) ($orderData['client_id'] ?? $clientId)
                || ! in_array($selectedCart->status, ['active', 'abandoned'], true)
                || ! $selectedCart->items()->exists()) {
                throw ValidationException::withMessages(['cart_id' => 'Корзина уже оформлена, пуста или принадлежит другому клиенту.']);
            }
        }
        $deliveryAddress = $orderData['delivery_address'] ?? [];
        $userData = $orderData['user'] ?? [];
        $recipient = $orderData['recipient'] ?? [];
        $deliveryMethodData = $orderData['delivery_method'] ?? [];
        $deliveryData = $this->buildDeliveryData($orderData, $deliveryAddress);
        // Для Яндекс.Доставки выбранный клиентом интервал хранится в оффере.
        // Дублируем его начальную дату в обычное поле заказа/адреса, которое
        // отображает админка и используют остальные интеграции.
        $deliveryDate = $deliveryAddress['delivery_date']
            ?? $deliveryData['scheduled_time']
            ?? null;
        $itemsTotal = $orderData['total'] ?? $this->calculateTotalFromItems($orderData['items'] ?? []);
        $deliveryCost = $this->resolveDeliveryCost($itemsTotal, $deliveryData);
        // Если в payload пришёл client_id (админ создаёт заказ за клиента) —
        // он имеет приоритет. Если в payload его нет — берём переданный.
        // Для гостевого заказа оба источника пусты и client_id остаётся NULL.
        $resolvedClientId = $orderData['client_id'] ?? $clientId;
        $deliveryMethodId = $this->resolveDeliveryMethodId($deliveryMethodData);

        $order = Order::create([
            'client_id' => $resolvedClientId,
            'status' => $this->resolveOrderStatus($orderData['status'] ?? null),
            'payment_status' => $this->resolvePaymentStatus($orderData['payment_status'] ?? null),
            // Временный плейсхолдер, чтобы пройти UNIQUE constraint на order_number;
            // после INSERT-а сразу перезаписываем на сам id (см. ниже).
            'order_number' => 'TMP-'.bin2hex(random_bytes(8)),
            'view_token' => $this->generateViewToken(),
            'checkout_idempotency_key' => $orderData['checkout_idempotency_key'] ?? null,
            'total_amount' => $itemsTotal + $deliveryCost,
            'payment_method' => $orderData['payment_method'] ?? null,
            'source' => $orderData['source'] ?? null,
            'delivery_method_id' => $deliveryMethodId,
            'delivery_data' => $deliveryData,
            'delivery_cost' => $deliveryCost,

            // Адрес доставки
            'country_code' => $deliveryAddress['country'] ?? null,
            'city_name' => $deliveryAddress['city'] ?? null,
            'delivery_comment' => $deliveryAddress['delivery_comment'] ?? null,
            'delivery_date' => $this->formatDeliveryDate($deliveryDate),

            // Заметки
            'notes' => $orderData['notes'] ?? $deliveryAddress['buyer_comment'] ?? null,

            // Email покупателя — для гостевых заказов, когда client_id = NULL.
            // Для авторизованных клиентов оставляем NULL: email есть в client->email.
            'email' => $userData['email'] ?? null,

            // Контактная информация (поля first_name/last_name/phone сейчас в схеме
            // orders отсутствуют — реальные данные получателя пишутся в order_addresses
            // ниже). Оставляем ключи на случай добавления колонок в будущем — Laravel
            // отфильтрует лишнее через $fillable.
            'first_name' => $userData['first_name'] ?? null,
            'last_name' => $userData['last_name'] ?? null,
            'phone' => $userData['phone'] ?? null,

            // IP/User-agent — полезно для гостевых заказов как анти-фрод сигнал.
            'ip_address' => $orderData['ip_address'] ?? null,
            'user_agent' => $orderData['user_agent'] ?? null,

            // UTM-атрибуция: метка берётся из куки utm_link_id (см.
            // docs/tasks/utm-tracking.md, решение #2). NULL если перехода по
            // UTM-ссылке не было. Параметры метки (utm_source, utm_campaign, …)
            // копируются в заказ, иначе карточка заказа показывает пустой источник.
            ...($orderData['traffic'] ?? []),
            ...$this->utmFieldsFor($orderData['utm_link_id'] ?? null),
            'utm_link_id' => $orderData['utm_link_id'] ?? null,

            // Временные метки
            'created_at' => now(),
        ]);

        // Единый номер заказа = primary key (например, 67715).
        // Это упрощает коммуникацию: один и тот же номер в админке, на витрине,
        // в письмах, в платёжках и в складских отгрузках.
        $order->forceFill(['order_number' => (string) $order->id])->save();

        $hasAddressData = ! empty(array_filter($deliveryAddress, fn ($value) => $value !== null && $value !== ''));
        $hasRecipientData = ! empty(array_filter($recipient, fn ($value) => $value !== null && $value !== ''));

        if ($hasAddressData || $hasRecipientData) {
            $order->address()->create([
                'recipient_first_name' => $recipient['first_name'] ?? null,
                'recipient_last_name' => $recipient['last_name'] ?? null,
                'recipient_middle_name' => $recipient['middle_name'] ?? null,
                'recipient_phone' => $recipient['phone'] ?? null,
                'country' => \App\Support\CountryName::fromInput($deliveryAddress['country'] ?? null),
                'region' => $deliveryAddress['region'] ?? null,
                'city' => $deliveryAddress['city'] ?? null,
                'postal_code' => $deliveryAddress['postal_code'] ?? null,
                'address' => $deliveryAddress['address'] ?? null,
                'entrance' => $deliveryAddress['entrance'] ?? null,
                'floor' => $deliveryAddress['floor'] ?? null,
                'delivery_comment' => $deliveryAddress['delivery_comment'] ?? null,
                'delivery_date' => $this->formatDeliveryDate($deliveryDate),
                'buyer_comment' => $deliveryAddress['buyer_comment'] ?? null,
            ]);
        }

        $this->historyService->logCreated($order);

        // Связываем заказ с корзиной клиента и помечаем её оформленной
        // (фича «Брошенная корзина» — см. docs/tasks/abandoned-cart.md, решение #1).
        // Останавливает триггерную цепочку напоминаний и наполняет «Заказы»/«Конверсию».
        //
        // Порядок важен: у гостя корзина привязана к guest_token, а не к client_id
        // (даже если заказ привязан к автоматически созданному клиенту — см.
        // docs/tasks/guest-client-auto-create.md). Поэтому сначала пробуем найти
        // корзину по client_id, а если её нет — по guest_token.
        $cartLinked = false;
        if ($selectedCart) {
            $selectedCart->update(['status' => 'ordered', 'ordered_at' => now(), 'updated_at' => now()]);
            $order->forceFill(['cart_id' => $selectedCart->id])->save();
            $cartLinked = true;
        }
        if (! $cartLinked && $recoveryCartToken) {
            $cartLinked = $this->linkRecoveryCartToOrder($order, $recoveryCartToken);
        }
        if ($resolvedClientId) {
            $cartLinked = $cartLinked || $this->linkCartToOrder($order, (int) $resolvedClientId);
        }
        if (! $cartLinked && ! empty($orderData['guest_token'])) {
            // Гостевая корзина по guest_token (универсальная корзина).
            // См. docs/tasks/universal-cart.md.
            $this->linkGuestCartToOrder($order, (string) $orderData['guest_token']);
        }

        return $order;
    }

    /**
     * Найти активную (status = 'active') или брошенную (status = 'abandoned')
     * корзину клиента, пометить её 'ordered' и привязать к заказу через
     * orders.cart_id. Приоритет — активная корзина; при её отсутствии берём
     * самую свежую брошенную (клиент мог вернуться по ссылке восстановления).
     */
    protected function linkCartToOrder(Order $order, int $clientId): bool
    {
        $cart = Cart::where('client_id', $clientId)
            ->whereIn('status', ['active', 'abandoned'])
            // Активная ('active') — раньше брошенной ('abandoned'): 0 < 1.
            ->orderByRaw("status = 'abandoned'")
            ->orderByDesc('created_at')
            ->first();

        if (! $cart) {
            return false;
        }

        $cart->update([
            'status' => 'ordered',
            'ordered_at' => now(),
            'updated_at' => now(),
        ]);

        $order->forceFill(['cart_id' => $cart->id])->save();

        return true;
    }

    /**
     * Привязать гостевой заказ к гостевой корзине по guest_token и пометить её
     * оформленной. Приоритет — активная корзина, затем брошенная (гость мог
     * вернуться по ссылке восстановления). См. docs/tasks/universal-cart.md.
     */
    protected function linkGuestCartToOrder(Order $order, string $guestToken): bool
    {
        $cart = Cart::where('guest_token', $guestToken)
            ->whereIn('status', ['active', 'abandoned'])
            ->orderByRaw("status = 'abandoned'")
            ->orderByDesc('created_at')
            ->first();

        if (! $cart) {
            return false;
        }

        $cart->update([
            'status' => 'ordered',
            'ordered_at' => now(),
            'updated_at' => now(),
        ]);

        $order->forceFill(['cart_id' => $cart->id])->save();

        return true;
    }

    /**
     * Связать заказ с конкретной корзиной, из которой пользователь вернулся по
     * ссылке в письме. Токен хранится в HttpOnly-cookie только на время
     * восстановления, поэтому не подменяет обычную привязку корзин.
     */
    protected function linkRecoveryCartToOrder(Order $order, string $recoveryToken): bool
    {
        $cart = Cart::where('recovery_token', $recoveryToken)
            ->whereIn('status', ['active', 'abandoned'])
            ->first();

        if (! $cart) {
            return false;
        }

        $cart->update([
            'status' => 'ordered',
            'ordered_at' => now(),
            'updated_at' => now(),
        ]);

        $order->forceFill(['cart_id' => $cart->id])->save();

        return true;
    }

    /**
     * Уникальный 32-символьный hex-токен для публичной ссылки /orders/{token}.
     */
    /**
     * Поля utm_* заказа из UTM-метки (пусто, если заказ пришёл не по метке).
     * Метка может быть уже удалена (soft delete), но заказ к ней всё равно относится.
     */
    private function utmFieldsFor(mixed $linkId): array
    {
        if (! is_numeric($linkId)) {
            return [];
        }

        return UtmLink::withTrashed()->find((int) $linkId)?->orderUtmAttributes() ?? [];
    }

    private function generateViewToken(): string
    {
        do {
            $token = bin2hex(random_bytes(16));
        } while (Order::where('view_token', $token)->exists());

        return $token;
    }

    private function calculateTotalFromItems(array $items): float
    {
        $total = 0;

        foreach ($items as $item) {
            $quantity = (int) ($item['quantity'] ?? 0);
            $price = (float) ($item['price'] ?? 0);

            $total += $quantity * $price;
        }

        return round($total, 2);
    }

    private function resolveDeliveryMethodId(array $deliveryMethodData): ?int
    {
        $name = $deliveryMethodData['name'] ?? null;

        if (! $name) {
            return null;
        }

        return DeliveryMethod::query()
            ->where('name', $name)
            ->value('id');
    }

    private function buildDeliveryData(array $orderData, array $deliveryAddress): ?array
    {
        $data = $orderData['delivery_data'] ?? [];
        if (! is_array($data)) {
            $data = [];
        }

        // CDEK data is calculated by its own public endpoint and must retain its
        // city code, tariff and pickup point instead of being normalized as Yandex.
        if (($data['provider'] ?? null) === 'cdek') {
            return array_filter([
                'provider' => 'cdek',
                'delivery_type' => $data['delivery_type'] ?? null,
                'tariff_code' => $data['tariff_code'] ?? null,
                'tariff_name' => $data['tariff_name'] ?? null,
                'delivery_mode' => $data['delivery_mode'] ?? null,
                'price' => $data['price'] ?? null,
                'currency' => $data['currency'] ?? 'RUB',
                'period' => $data['period'] ?? null,
                'destination' => $data['destination'] ?? null,
                'pvz' => $data['pvz'] ?? null,
            ], fn ($value) => $value !== null);
        }

        // Почта России: данные уже проверены PochtaDeliveryService::revalidateCheckout().
        if (($data['provider'] ?? null) === 'pochta') {
            return array_filter([
                'provider' => 'pochta',
                'delivery_type' => $data['delivery_type'] ?? null,
                'tariff_code' => $data['tariff_code'] ?? null,
                'tariff_name' => $data['tariff_name'] ?? null,
                'mail_type' => $data['mail_type'] ?? null,
                'mail_category' => $data['mail_category'] ?? null,
                'delivery_mode' => $data['delivery_mode'] ?? null,
                'price' => $data['price'] ?? null,
                'currency' => $data['currency'] ?? 'RUB',
                'period' => $data['period'] ?? null,
                'destination' => $data['destination'] ?? null,
                'pvz' => $data['pvz'] ?? null,
            ], fn ($value) => $value !== null);
        }

        $offerId = $orderData['yandex_offer'] ?? $data['offer_id'] ?? null;
        $deliveryType = $orderData['delivery_type'] ?? $data['delivery_type'] ?? null;
        $pvzId = $orderData['pvz_code'] ?? $data['pvz']['id'] ?? null;
        $destinationCoordinates = $orderData['destination_coordinates'] ?? $data['destination']['coordinates'] ?? null;
        $pvzCoordinates = $orderData['pvz_coordinates'] ?? $data['pvz']['coordinates'] ?? null;

        if (! $offerId && ! $deliveryType && ! $pvzId && ! $destinationCoordinates && ! $pvzCoordinates) {
            return null;
        }

        return array_filter([
            'provider' => 'yandex',
            'delivery_type' => $deliveryType ?? ($pvzId ? 'pickup' : 'courier'),
            'tariff_code' => $orderData['tariff_code'] ?? $data['tariff_code'] ?? null,
            'offer_id' => $offerId,
            'price' => $data['price'] ?? null,
            'scheduled_time' => $orderData['scheduled_time'] ?? $data['scheduled_time'] ?? null,
            'delivery_interval' => $data['delivery_interval'] ?? null,
            'pvz' => $pvzId ? array_filter([
                'id' => $pvzId,
                'address' => $orderData['pvz_address'] ?? $data['pvz']['address'] ?? null,
                'coordinates' => $pvzCoordinates,
                'schedule' => $data['pvz']['schedule'] ?? null,
            ], fn ($value) => $value !== null) : null,
            'destination' => $destinationCoordinates ? [
                'address' => $deliveryAddress['address'] ?? $data['destination']['address'] ?? null,
                'coordinates' => $destinationCoordinates,
            ] : ($data['destination'] ?? null),
        ], fn ($value) => $value !== null);
    }

    /**
     * Стоимость доставки при создании заказа — это цена выбранного тарифа.
     *
     * Бесплатная доставка здесь НЕ определяется: её условия зависят от суммы
     * выкупа после скидок, промокода и акций, которые применяются позже.
     * Обнуление выполняет FreeShippingService::applyToOrder() уже после этих
     * шагов (см. docs/tasks/free-shipping.md).
     */
    private function resolveDeliveryCost(float $itemsTotal, ?array $deliveryData): float
    {
        if (! $deliveryData) {
            return 0.0;
        }

        return round((float) ($deliveryData['price'] ?? 0), 2);
    }

    private function resolveOrderStatus(?string $status): string
    {
        if (! $status) {
            return OrderStatus::NEW->value;
        }

        try {
            return OrderStatus::from($status)->value;
        } catch (\ValueError) {
            return OrderStatus::NEW->value;
        }
    }

    private function resolvePaymentStatus(?string $paymentStatus): string
    {
        if (! $paymentStatus) {
            return PaymentStatus::PENDING->value;
        }

        try {
            return PaymentStatus::from($paymentStatus)->value;
        } catch (\ValueError) {
            return PaymentStatus::PENDING->value;
        }
    }

    /**
     * Форматировать дату доставки
     */
    private function formatDeliveryDate($date): ?string
    {
        if (empty($date)) {
            return null;
        }

        try {
            return \Carbon\Carbon::parse($date)
                ->setTimezone(config('app.timezone'))
                ->format('Y-m-d H:i:s');
        } catch (\Exception $e) {
            Log::warning('Failed to parse delivery_date', [
                'date' => $date,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Создать позиции заказа из валидированных товаров
     *
     * @param  Order  $order  Заказ
     * @param  array  $validatedItems  Валидированные позиции
     * @return array Массив с итоговыми суммами
     */
    public function createOrderItems(Order $order, array $validatedItems)
    {
        try {
            $orderTotal = 0;
            $totalDiscount = 0;
            $totalPromoDiscount = 0;
            $itemsCreated = 0;

            foreach ($validatedItems as $item) {
                $quantity = $item['quantity'];
                $finalPrice = $item['final_price'];

                // Рассчитываем суммы для позиции
                $subtotal = $finalPrice * $quantity;
                $discountAmount = $item['discount_amount'] * $quantity;
                $promoDiscount = $item['promo_discount'] * $quantity;

                // Создаем позицию заказа
                $orderItem = $order->items()->create([
                    'order_id' => $order->id,
                    'product_id' => $item['product_id'],
                    'product_variant_id' => $item['variant_id'],
                    // Цвет, выбранный в корзине; иначе цвет самого варианта.
                    'color_id' => $item['color_id']
                        ?? (! empty($item['variant_id']) ? \App\Models\ProductVariant::query()->whereKey($item['variant_id'])->value('color_id') : null),
                    'quantity' => $quantity,
                    'price' => $finalPrice,
                    // Скидка за штуку: так её читают карточка заказа, страница заказа, чеки и пересчёт скидок.
                    'discount' => round($item['discount_amount'] + $item['promo_discount'], 2),
                    'tier_promotion_id' => $item['tier_promotion_id'] ?? null,
                    'tier_discount_percent' => $item['tier_discount_percent'] ?? null,
                    //                'subtotal' => $subtotal,
                    //                'name' => $item['name'] ?? null,
                    //                'original_price' => $item['original_price'],
                ]);

                // stock_quantity не уменьшаем здесь: это зеркало остатка
                // из МойСклад (см. ProductsAndVariantsSyncWithMoySkladService),
                // сайт его не трогает. Резервирование под заказ выполняется
                // на стороне МойСклад (см. OrderService::pushOrder()).

                // Суммируем итоги
                $orderTotal += $subtotal;
                $totalDiscount += $discountAmount;
                $totalPromoDiscount += $promoDiscount;
                $itemsCreated++;

            }

            return [
                'order_total' => round($orderTotal, 2),
                'total_discount' => round($totalDiscount, 2),
                'total_promo_discount' => round($totalPromoDiscount, 2),
                'items_created' => $itemsCreated,
            ];

        } catch (\Exception $exception) {
            Log::error([
                'message' => $exception->getMessage(),
                'line' => $exception->getLine(),
                'trace' => $exception->getTraceAsString(),
            ]);
        }

    }

    /**
     * Применить промокод к заказу и обновить суммы
     *
     * @param  Order  $order  Заказ
     * @param  PromoCode  $promoCode  Промокод
     * @param  float  $orderTotal  Сумма заказа до скидок
     * @param  float  $totalDiscount  Скидка от товаров
     * @param  float  $totalPromoDiscount  Скидка от промокода
     */
    public function applyPromoCodeToOrder(
        Order $order,
        PromoCode $promoCode,
        float $orderTotal,
        float $totalDiscount,
        float $totalPromoDiscount
    ): void {
        // Общая скидка = скидка товаров + скидка промокода
        $totalDiscountAmount = $totalDiscount + $totalPromoDiscount;
        $totalAmountOriginal = $orderTotal + $totalDiscountAmount;

        // Обновляем заказ с информацией о промокоде и скидках
        $order->update([
            'promo_code_id' => $promoCode->id,
            'total_amount_original' => round($totalAmountOriginal, 2),
            'discount_amount' => round($totalDiscountAmount, 2),
            'total_promo_discount' => round($totalPromoDiscount, 2),
            'total_items_discount' => round($totalDiscount, 2),
        ]);

        // Создаем запись об использовании промокода
        $usage = $promoCode->usages()->create([
            'client_id' => $order->client_id,
            'order_id' => $order->id,
            'discount_amount' => round($totalPromoDiscount, 2), // ← используем существующее поле
        ]);

        // Увеличиваем счетчик использований промокода
        $promoCode->increment('times_used');

        // Обновляем итоговую сумму заказа
        $order->updateTotalAmount();

    }

    /**
     * Применить акцию к заказу
     *
     * @param  Order  $order  Заказ
     * @param  int  $promotionId  ID акции
     * @param  int  $giftProductId  ID выбранного подарка
     * @param  bool  $useDiscountInstead  Использовать скидку вместо подарка
     * @param  int|null  $giftVariantId  ID конкретного варианта подарка (размер/цвет)
     */
    public function applyPromotionToOrder(
        Order $order,
        int $promotionId,
        int $giftProductId,
        bool $useDiscountInstead = false,
        ?int $giftVariantId = null,
        ?int $clientId = null
    ): void {
        $promotion = Promotion::find($promotionId);

        if (! $promotion) {
            Log::warning('Promotion not found', ['promotion_id' => $promotionId]);

            return;
        }

        if (! $promotion->isActive()) {
            Log::warning('Promotion is not active', ['promotion_id' => $promotionId]);

            return;
        }

        try {
            $this->promotionService->applyPromotionToOrder(
                $order,
                $promotion,
                $giftProductId,
                $useDiscountInstead,
                $giftVariantId,
                $clientId
            );

            Log::info('Promotion applied to order', [
                'order_id' => $order->id,
                'promotion_id' => $promotionId,
                'gift_product_id' => $giftProductId,
                'gift_variant_id' => $giftVariantId,
                'used_discount_instead' => $useDiscountInstead,
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to apply promotion to order', [
                'order_id' => $order->id,
                'promotion_id' => $promotionId,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Применить несколько акций к заказу (накопительные/стекируемые подарки).
     *
     * @param  Order  $order  Заказ
     * @param  array  $selections  Массив выборов акций:
     *   [['promotion_id'=>int,'gift_product_id'=>?int,
     *     'gift_product_variant_id'=>?int,'use_discount_instead'=>bool], ...]
     */
    public function applyPromotionsToOrder(Order $order, array $selections, ?int $clientId = null): void
    {
        if (empty($selections)) {
            return;
        }

        try {
            $this->promotionService->applyPromotionsToOrder($order, $selections, $clientId);

            Log::info('Promotions applied to order', [
                'order_id' => $order->id,
                'promotion_ids' => array_values(array_filter(array_map(
                    fn ($s) => $s['promotion_id'] ?? null,
                    $selections
                ))),
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to apply promotions to order', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Обновить итоговые суммы заказа без промокода
     *
     * @param  Order  $order  Заказ
     * @param  array  $totals  Итоговые суммы
     */
    public function updateOrderTotals(Order $order, array $totals): void
    {
        $order->update([
            'discount_amount'      => $totals['total_discount'] + ($totals['total_promo_discount'] ?? 0),
            'total_items_discount' => $totals['total_discount'] ?? 0,
            'total_promo_discount' => $totals['total_promo_discount'] ?? 0,
        ]);

        $order->updateTotalAmount();
    }

    /**
     * Отменить заказ и вернуть товары на склад
     *
     * @param  Order  $order  Заказ
     * @param  string  $reason  Причина отмены
     * @return bool Успешность операции
     */
    public function cancelOrder(Order $order, ?string $reason = null): bool
    {
        try {
            // stock_quantity — зеркало остатка из МойСклад (см.
            // ProductsAndVariantsSyncWithMoySkladService), сайт его больше не
            // трогает: раньше здесь был incrementMoney без симметричного
            // decrement при создании заказа, что при повторных заказ/отмена
            // раздувало остаток на сайте относительно реального. Актуальное
            // доступное количество (с учётом резерва под активные заказы)
            // приходит из МойСклад при следующей синхронизации.

            // Возвращаем использование промокода и акций. Подарок остаётся в заказе: клиент может оплатить
            // уже после автоотмены, и заказ, возвращённый в работу, должен уехать с подарком (заказ 43350).
            app(OrderUsageService::class)->release($order);

            // Обновляем статус заказа
            $previousStatus = $order->status;
            $order->update([
                'status' => OrderStatus::CANCELLED,
                'cancellation_reason' => $reason,
                'cancelled_at' => now(),
            ]);
            $this->historyService->logStatusChange($order, $previousStatus, OrderStatus::CANCELLED, $reason);

            $this->refundGiftCardOnCancellation($order);

            // Если заказ уже выгружен в МойСклад — обновляем документ там же,
            // чтобы отражённая в МойСклад информация не расходилась с сайтом.
            if ($order->moysklad_order_uuid) {
                \App\Jobs\SyncOrderToMoySkladJob::dispatch($order->id);
            }

            // Возвращаем товар на склад МойСклад, если он был списан через
            // отгрузку (demand) при создании заказа.
            if ($order->moysklad_demand_uuid) {
                \App\Jobs\ReturnOrderStockToMoySkladJob::dispatch($order->id);
            }

            Log::info('Order cancelled', [
                'order_id' => $order->id,
                'reason' => $reason,
            ]);

            return true;

        } catch (\Exception $e) {
            Log::error('Failed to cancel order', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Обновить статус заказа
     *
     * @param  Order  $order  Заказ
     * @param  OrderStatus  $status  Новый статус
     * @return bool Успешность операции
     */
    public function updateOrderStatus(Order $order, OrderStatus $status): bool
    {
        try {
            $previousStatus = $order->status;
            // Возврат из отмены: сертификат, которым оплачена часть заказа, списываем снова.
            if ($previousStatus === OrderStatus::CANCELLED && ! $this->giftCardService->holdForOrder($order)) {
                return false;
            }
            $order->update([
                'status' => $status,
                'updated_at' => now(),
            ]);
            $this->historyService->logStatusChange($order, $previousStatus, $status);

            // Специальные действия для определенных статусов
            if ($status === OrderStatus::DELIVERED) {
                $order->update(['delivered_at' => now()]);
            }

            // Если заказ уже выгружен в МойСклад — обновляем документ там же.
            if ($order->moysklad_order_uuid) {
                \App\Jobs\SyncOrderToMoySkladJob::dispatch($order->id);
            }

            // «Возврат товара»: клиент не забрал заказ, товар вернулся
            // отправителю. Списание в МойСклад произошло сразу при создании
            // заказа (см. SyncOrderToMoySkladJob), поэтому нужно физически
            // вернуть товар на склад — распровести demand. Срабатывает и
            // при ручной смене статуса менеджером, и при автоматической
            // (см. YandexOrderObserver/CdekOrderObserver).
            if ($status === OrderStatus::PRODUCT_RETURN && $order->moysklad_demand_uuid) {
                \App\Jobs\ReturnOrderStockToMoySkladJob::dispatch($order->id);
            }

            Log::info('Order status updated', [
                'order_id' => $order->id,
                'status' => $status->value,
            ]);

            return true;

        } catch (\Exception $e) {
            Log::error('Failed to update order status', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Получить сводку по заказу
     *
     * @param  Order  $order  Заказ
     * @return array Сводка
     */
    public function getOrderSummary(Order $order): array
    {
        // loadMissing, чтобы не затереть уже эагер-загруженные ранее
        // вложенные связи (например client.profile из OrderViewController).
        $order->loadMissing(['items', 'client', 'promoCode', 'address']);

        $itemsCount = $order->items->sum('quantity');
        $subtotal = $order->items->sum(function ($item) {
            return $item->original_price * $item->quantity;
        });

        return [
            'order_id' => $order->id,
            'order_number' => $order->order_number ?? "ORD-{$order->id}",
            'status' => $order->status,
            'payment_status' => $order->payment_status,

            // Клиент (для гостевых заказов order->client = null — берём из самого заказа)
            'client' => [
                'id' => $order->client?->id,
                'name' => trim(($order->first_name ?? '').' '.($order->last_name ?? '')) ?: null,
                'email' => $order->client?->email ?? $order->email,
                'phone' => $order->phone ?? $order->address?->recipient_phone,
                'is_guest' => $order->client_id === null,
            ],

            // Суммы
            'subtotal' => round($subtotal, 2),
            'discount_amount' => round($order->discount_amount, 2),
            'total_amount' => round($order->total_amount, 2),
            'items_count' => $itemsCount,

            // Промокод
            'promo_code' => $order->promoCode ? [
                'code' => $order->promoCode->code,
                'discount_type' => $order->promoCode->discount_type,
                'discount_amount' => $order->promoCode->discount_amount,
            ] : null,

            // Доставка
            'delivery' => [
                'address' => $order->delivery_address,
            ],

            // Даты
            'created_at' => $order->created_at->format('Y-m-d H:i:s'),
            'updated_at' => $order->updated_at->format('Y-m-d H:i:s'),
            'confirmed_at' => $order->confirmed_at?->format('Y-m-d H:i:s'),
            'delivered_at' => $order->delivered_at?->format('Y-m-d H:i:s'),
        ];
    }

    public function applyGiftCardToOrder(
        Order $order,
        GiftCard $giftCard,
        float $orderTotal
    ): array {
        try {
            // Применяем карту через сервис
            $result = $this->giftCardService->applyToOrder($giftCard, $order, $orderTotal);

            // Обновляем заказ
            $order->update([
                'gift_card_id' => $giftCard->id,
                'gift_card_amount' => $result['amount_used'],
                'total_amount' => $result['order_total_after'],
            ]);

            // Сертификат покрыл весь заказ: он оплачен уже при создании. Событие OrderPaid здесь не нужно —
            // карты, подарок и МойСклад контроллеры запускают сами, письмо об оплате — notifyPaidByGiftCard().
            Order::withoutEvents(fn () => $order->settleByGiftCard());
            //
            //            Log::info('Gift card applied to order in OrderCreationService', [
            //                'order_id' => $order->id,
            //                'gift_card_id' => $giftCard->id,
            //                'amount_used' => $result['amount_used'],
            //            ]);

            return $result;

        } catch (Exception $e) {
            Log::error('Failed to apply gift card in OrderCreationService', [
                'order_id' => $order->id,
                'gift_card_id' => $giftCard->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /** Сообщение «Оплата получена» по заказу, целиком оплаченному сертификатом. Вызывать после commit. */
    public function notifyPaidByGiftCard(Order $order): void
    {
        try {
            $order = $order->fresh();
            if ($order?->isPaid() && $order->payment_id === Order::PAID_BY_GIFT_CARD) {
                app(\App\Services\Notifications\OrderNotificationService::class)->notifyOrderPaid($order);
            }
        } catch (\Throwable $e) {
            Log::error('Failed to queue the order paid notification', [
                'order_id' => $order?->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Обновление сумм заказа с учетом подарочной карты
     */
    public function updateOrderTotalsWithGiftCard(
        Order $order,
        array $totals,
        ?float $giftCardAmount = null
    ): void {
        $orderTotal = $totals['order_total'];

        // Если есть подарочная карта, вычитаем её
        if ($giftCardAmount && $giftCardAmount > 0) {
            $orderTotal = max(0, $orderTotal - $giftCardAmount);
        }

        $order->update([
            'total_amount_original' => $totals['order_total'],
            'total_items_discount' => $totals['total_discount'],
            'total_amount' => $orderTotal,
        ]);
    }

    /**
     * Проверка: содержит ли заказ подарочный сертификат
     */
    public function containsGiftCardProduct(array $items): bool
    {
        foreach ($items as $item) {
            $product = \App\Models\Product::find($item['product_id']);

            if ($product && $product->name === 'Подарочный сертификат') {
                return true;
            }
        }

        return false;
    }

    /**
     * Извлечение номинала из варианта подарочного сертификата
     */
    public function extractGiftCardNominal(array $item): ?float
    {
        if (isset($item['product_variant_id'])) {
            $variant = \App\Models\ProductVariant::find($item['product_variant_id']);
            if ($variant) {
                return (float) $variant->price;
            }

        }

        return null;
    }

    /**
     * Возврат средств на подарочную карту при отмене заказа
     */
    public function refundGiftCardOnCancellation(Order $order): void
    {
        if (! $order->hasGiftCard()) {
            return;
        }

        try {
            $returned = $this->giftCardService->releaseForOrder($order);
            if ($returned > 0) {
                Log::info('Gift card refunded on order cancellation', [
                    'order_id' => $order->id,
                    'gift_card_id' => $order->gift_card_id,
                    'refund_amount' => $returned,
                ]);
            }

        } catch (Exception $e) {
            Log::error('Failed to refund gift card on cancellation', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            // Не выбрасываем исключение, чтобы не блокировать отмену заказа
        }
    }
}
