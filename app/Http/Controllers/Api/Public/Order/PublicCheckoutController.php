<?php

namespace App\Http\Controllers\Api\Public\Order;

use App\Http\Controllers\Controller;
use App\Http\Requests\Order\CreateOrderRequest;
use App\Models\Client;
use App\Services\Payment\RobokassaService;
use App\Models\DeliveryMethod;
use App\Models\Order;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Client\GuestClientService;
use App\Services\Client\ClientConsentService;
use App\Services\Delivery\CdekDeliveryService;
use App\Services\Delivery\FreeShippingService;
use App\Services\GiftCard\GiftCardService;
use App\Services\Notifications\OrderNotificationService;
use App\Services\Order\OrderCreationService;
use App\Services\Order\OrderValidationService;
use App\Services\PromoCode\PromoCodeValidationService;
use App\Services\Traffic\TrafficVisitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\QueryException;

/**
 * Публичный чекаут: оформление заказа без авторизации (гость) и для
 * авторизованного клиента (через опциональный Bearer-токен).
 *
 * Логика повторяет OrderController::store, но:
 *  - не падает на 401 при отсутствии auth;
 *  - запрещает админам пользоваться этим endpoint'ом (для них есть /api/orders);
 *  - подставляет client_id = NULL при гостевом заказе.
 */
class PublicCheckoutController extends Controller
{
    public function __construct(
        protected OrderValidationService $orderValidationService,
        protected OrderCreationService $orderCreationService,
        protected PromoCodeValidationService $promoValidationService,
        protected GiftCardService $giftCardService,
        protected OrderNotificationService $orderNotificationService,
        protected GuestClientService $guestClientService,
        protected CdekDeliveryService $cdekDeliveryService,
        protected FreeShippingService $freeShippingService,
    ) {}

    public function store(CreateOrderRequest $request): JsonResponse
    {
        // Маршрут публичный (без auth-middleware), но если клиент прислал
        // валидный Bearer-токен — резолвим его через sanctum-гард и привязываем
        // заказ к этому клиенту. Если токена нет или он недействителен —
        // $authUser останется NULL и заказ оформится как гостевой.
        $authUser = Auth::guard('sanctum')->user();

        // Админам сюда нельзя — для них есть /api/orders (там они выбирают
        // client_id и проходят другие проверки прав). Иначе админ-токен
        // в публичном endpoint мог бы случайно создать заказ без client_id.
        if ($authUser instanceof User) {
            return $this->errorResponse(
                'Этот endpoint предназначен для покупателей. Используйте /api/orders.',
                403
            );
        }

        // Robokassa на закрытом тесте доступна только клиентам из списка email
        // (ROBOKASSA_ALLOWED_EMAILS): остальным заказ с этим способом не создаём.
        if ($request->input('payment_method') === RobokassaService::PAYMENT_METHOD
            && ! app(RobokassaService::class)->isOfferedTo($authUser instanceof Client ? $authUser : null)) {
            return $this->errorResponse('Этот способ оплаты сейчас недоступен. Выберите другой.', 422);
        }

        // Один ключ создаётся витриной на всё время оформления. Если ответ
        // потерялся в сети или запрос пришёл дважды одновременно, возвращаем
        // уже созданный заказ вместо второго такого же.
        $idempotencyKey = $this->resolveIdempotencyKey($request);
        if ($idempotencyKey) {
            $existingOrder = Order::query()
                ->where('checkout_idempotency_key', $idempotencyKey)
                ->first();

            if ($existingOrder) {
                return $this->createdOrderResponse($existingOrder);
            }
        }

        DB::beginTransaction();

        try {
            $validated = $request->validated();
            $validated['checkout_idempotency_key'] = $idempotencyKey;

            // Два одновременных оформления одного клиента (две вкладки) проверили бы промокод до записи об
            // использовании и применили бы его дважды. Блокировка идёт первым запросом транзакции: второе
            // оформление ждёт первое и уже видит его использование.
            if ($authUser instanceof Client && ! empty($validated['promo_code'])) {
                Client::query()->whereKey($authUser->id)->lockForUpdate()->first(['id']);
            }

            /** @var Client|null $orderClient */
            $orderClient = $authUser instanceof Client ? $authUser : null;

            // Для гостя client_id всегда NULL — не позволяем фронту его подделать
            // (даже если в payload пришло client_id, его игнорируем).
            if ($orderClient === null) {
                unset($validated['client_id']);

                // Гостевая корзина: токен из HttpOnly-cookie — для привязки заказа
                // к серверной корзине гостя (универсальная корзина). См.
                // docs/tasks/universal-cart.md.
                $validated['guest_token'] = $request->cookie(config('cart.cookie.name', 'guest_token'));

                // Наполняем базу «Клиенты → Все клиенты»: находим/создаём клиента
                // по email или телефону гостя и ПРИВЯЗЫВАЕМ заказ к нему
                // (orders.client_id). Заказ попадает в историю клиента и перестаёт
                // считаться «гостевым».
                //
                // ВАЖНО: $orderClient намеренно остаётся null для валидации
                // промокодов ниже — промокоды проверяются по «гостевым» правилам.
                // Иначе, введя чужой email/телефон, гость мог бы получить доступ
                // к персональным промокодам этого клиента (подделка личности).
                // Привязка заказа к client_id безопасна (это лишь атрибуция),
                // а доступ к персональным скидкам — нет.
                // См. docs/tasks/guest-client-auto-create.md.
                $guestClient = $this->guestClientService->findOrCreateFromOrderData($validated);
                if ($guestClient !== null) {
                    $validated['client_id'] = $guestClient->id;
                }
            } else {
                $validated['client_id'] = $orderClient->id;
            }

            // Собираем тех-метаданные (IP/UA) — особенно важно для гостевых заказов
            // как сигнал анти-фрода и для разруливания спорных ситуаций.
            $validated['ip_address'] = $request->ip();
            $validated['user_agent'] = $request->userAgent();

            // UTM-атрибуция: метка пришла в куке от редирект-трекера /go/{slug}
            // (см. docs/tasks/utm-tracking.md, решение #2).
            $validated['utm_link_id'] = $this->resolveUtmLinkId($request);
            // Откуда пришёл покупатель: последний визит по ключу из cookie. Только с сервера, не из запроса.
            // Сбой учёта источников не должен мешать оформить заказ.
            $validated['traffic'] = rescue(fn () => app(TrafficVisitService::class)->orderAttributes(
                $request->cookie(TrafficVisitService::COOKIE),
                $validated['utm_link_id'],
            ), []);

            // 1. Промокод
            $promoCode = null;
            if (! empty($validated['promo_code'])) {
                $promoResult = $this->promoValidationService->validate(
                    $validated['promo_code'],
                    $orderClient
                );

                if (! $promoResult['success']) {
                    return $this->errorResponse(
                        $promoResult['message'],
                        422,
                        [
                            'code' => $promoResult['code'] ?? null,
                            'details' => $promoResult,
                        ]
                    );
                }

                $promoCode = $promoResult['promo_code'];
            }

            // В заказе одни подарочные сертификаты: промокоды и акции на них не действуют, поэтому не применяем
            // их совсем — иначе промокод списался бы с нулевой скидкой, а подарок некуда было бы везти.
            $onlyCertificates = Product::query()
                ->whereIn('id', array_column($validated['items'], 'product_id'))
                ->where('name', '!=', PromoCode::GIFT_CARD_PRODUCT_NAME)
                ->doesntExist();
            if ($onlyCertificates) {
                $promoCode = null;
                $validated['promotions'] = [];
            }

            // 2. Подарочная карта (применение по коду)
            $giftCard = null;
            if (! empty($validated['gift_card_code'])) {
                $giftCardValidation = $this->giftCardService->validate($validated['gift_card_code']);

                if (! $giftCardValidation['valid']) {
                    return $this->errorResponse($giftCardValidation['message'], 422);
                }

                $giftCard = $giftCardValidation['gift_card'];
            }

            // 3. Валидация позиций
            $promotions = $validated['promotions'] ?? [];
            $primaryPromotionId = $promotions[0]['promotion_id'] ?? null;
            $itemsValidation = $this->orderValidationService->validateOrderItems(
                $validated['items'],
                $promoCode,
                $primaryPromotionId,
                $orderClient
            );

            if (! $itemsValidation['valid']) {
                DB::rollBack();

                return $this->validationErrorResponse($itemsValidation['errors']);
            }

            // Минимальная сумма заказа промокода («Красный конверт»: сертификат от 3 000 ₽). Считается по товарам
            // после товарных скидок, до промокода, без доставки.
            if ($promoCode && (float) $promoCode->min_order_amount > 0) {
                $minimum = $this->promoValidationService->checkMinimumOrderAmount(
                    $promoCode,
                    $this->promoValidationService->itemsAmountBeforePromo($itemsValidation['validated_items'])
                );
                if (! $minimum['success']) {
                    DB::rollBack();

                    return $this->errorResponse($minimum['message'], 422, ['code' => $minimum['code'], 'details' => $minimum]);
                }
            }

            // Покупатель выбрал пункт выдачи СДЭК, но данные пришли без тарифа (витрина шлёт
            // только pvz_code) — раньше заказ сохранялся в формате Яндекса, и в админке
            // СДЭК «терял» пункт. Собираем данные СДЭК, тариф и город пункта считаем на сервере.
            $cdekMethodCode = DeliveryMethod::query()
                ->where('name', $validated['delivery_method']['name'] ?? '')
                ->whereIn('code', ['cdek_pickup', 'cdek_postamat'])
                ->value('code');
            if ($cdekMethodCode && ($validated['delivery_data']['provider'] ?? null) !== 'cdek') {
                $given = is_array($validated['delivery_data'] ?? null) ? $validated['delivery_data'] : [];
                $pvzCode = $validated['pvz_code'] ?? $given['pvz']['code'] ?? $given['pvz_code'] ?? $given['pvz']['id'] ?? null;

                if ($pvzCode) {
                    $isPostamat = $cdekMethodCode === 'cdek_postamat';
                    $validated['delivery_data'] = $this->cdekDeliveryService->completeDelivery([
                        'provider' => 'cdek',
                        'delivery_type' => $isPostamat ? 'postamat' : 'pickup',
                        'pvz' => array_filter([
                            'code' => (string) $pvzCode,
                            'type' => $isPostamat ? 'POSTAMAT' : 'PVZ',
                            'address' => $validated['pvz_address'] ?? $given['pvz']['address'] ?? null,
                            'coordinates' => $validated['pvz_coordinates'] ?? $given['pvz']['coordinates'] ?? null,
                        ], fn ($value) => $value !== null),
                    ], $itemsValidation['validated_items']);
                }
            }

            // Курьер СДЭК обязан прийти с городом и тарифом СДЭК. Раньше такой заказ принимался
            // без них (заказ 41378), и модуль СДЭК потом отвечал «не выбран тариф».
            if (($validated['delivery_data']['provider'] ?? null) !== 'cdek'
                && DeliveryMethod::query()
                    ->where('name', $validated['delivery_method']['name'] ?? '')
                    ->where('code', 'cdek_courier')
                    ->exists()
            ) {
                DB::rollBack();

                return $this->errorResponse('Выберите тариф курьерской доставки СДЭК: укажите город и адрес и выберите вариант доставки.', 422);
            }

            if (($validated['delivery_data']['provider'] ?? null) === 'cdek') {
                $deliveryMethod = DeliveryMethod::query()
                    ->where('name', $validated['delivery_method']['name'] ?? '')
                    ->whereIn('code', ['cdek_courier', 'cdek_pickup', 'cdek_postamat'])
                    ->first();

                if (! $deliveryMethod) {
                    DB::rollBack();

                    return $this->errorResponse('Выберите способ доставки СДЭК.', 422);
                }

                try {
                    $validated['delivery_data'] = $this->cdekDeliveryService->revalidateCheckout(
                        $validated['delivery_data'],
                        $itemsValidation['validated_items'],
                    );
                } catch (\InvalidArgumentException $exception) {
                    DB::rollBack();

                    return $this->errorResponse($exception->getMessage(), 422);
                }
            }

            // Почта России: тариф и цена проверяются свежим расчётом, из запроса берутся только
            // выбранный вид отправления, отделение и адрес. Без выбранного тарифа заказ не принимаем.
            $pochtaMethodCode = DeliveryMethod::query()
                ->where('name', $validated['delivery_method']['name'] ?? '')
                ->whereIn('code', \App\Services\Delivery\PochtaDeliveryService::METHOD_CODES)
                ->value('code');
            if ($pochtaMethodCode) {
                if (! \App\Services\Delivery\PochtaDeliveryService::visibleTo($request->user('sanctum'))) {
                    DB::rollBack();

                    return $this->errorResponse('Доставка Почтой России пока недоступна. Выберите другой способ доставки.', 422);
                }

                if (($validated['delivery_data']['provider'] ?? null) !== 'pochta') {
                    DB::rollBack();

                    return $this->errorResponse('Выберите вариант доставки Почтой России: укажите адрес и выберите тариф.', 422);
                }

                try {
                    $validated['delivery_data'] = app(\App\Services\Delivery\PochtaDeliveryService::class)->revalidateCheckout(
                        $validated['delivery_data'],
                        $itemsValidation['validated_items'],
                        $pochtaMethodCode,
                    );

                    // Индекс отделения или найденный по адресу — в адрес заказа, он нужен при отправке.
                    $postalCode = $validated['delivery_data']['destination']['index'] ?? null;
                    if ($postalCode && blank($validated['delivery_address']['postal_code'] ?? null)) {
                        $validated['delivery_address']['postal_code'] = (string) $postalCode;
                    }
                } catch (\InvalidArgumentException $exception) {
                    DB::rollBack();

                    return $this->errorResponse($exception->getMessage(), 422);
                } catch (\RuntimeException $exception) {
                    DB::rollBack();

                    return $this->errorResponse($exception->getMessage(), 503);
                }
            }

            // Яндекс.Доставка без цены в запросе: цену считаем на сервере, иначе
            // доставка получилась бы бесплатной из-за отсутствия цены.
            $yandexDelivery = app(\App\Services\Delivery\YandexDeliveryService::class)
                ->completeDelivery($validated, $itemsValidation['validated_items']);
            if ($yandexDelivery !== ($validated['delivery_data'] ?? [])) {
                $validated['delivery_data'] = $yandexDelivery;
            }

            // 4. Создаём заказ (client_id берётся из $validated['client_id'] или NULL)
            $order = $this->orderCreationService->createOrder(
                $validated,
                $orderClient?->id,
                $request->cookie('recovery_cart_token'),
            );

            // 5. Позиции
            // New public online orders use the configured reservation period.
            if (array_key_exists($order->payment_method ?? '', CloudPaymentsController::WIDGET_METHODS)
                || in_array($order->payment_method, ['yandex_pay', 'yandex_pay_split', 'robokassa'], true)) {
                $order->update(['reservation_expires_at' => now()->addHours((int) config('abandoned_order.reservation_hours', 2))]);
            }

            $totals = $this->orderCreationService->createOrderItems(
                $order,
                $itemsValidation['validated_items']
            );

            // 6. Применяем промокод
            if ($promoCode) {
                $this->orderCreationService->applyPromoCodeToOrder(
                    $order,
                    $promoCode,
                    $totals['order_total'],
                    $totals['total_discount'],
                    $totals['total_promo_discount']
                );
            } else {
                $this->orderCreationService->updateOrderTotals($order, $totals);
            }

            // Ступенчатые акции: скидка уже в ценах позиций, здесь — учёт использования и запись в историю.
            app(\App\Services\Promotion\TieredDiscountService::class)->recordForOrder($order, $itemsValidation['validated_items']);

            // 7. Акции (накопительные/стекируемые подарки)
            if (! empty($promotions)) {
                $this->orderCreationService->applyPromotionsToOrder(
                    $order, $promotions, $authUser instanceof Client ? $authUser->id : null
                );
            }

            // 7.5 Бесплатная доставка. Считается ПОСЛЕ промокода и акций: сумма
            // выкупа берётся из финальных цен позиций (order_items.price), т.е.
            // уже со всеми скидками. Если сумма ниже порога правила — доставка
            // остаётся платной. См. docs/tasks/free-shipping.md
            // Заказ из одних электронных сертификатов ничего не везёт: правило доставки к нему не применяется.
            $order->refresh()->load('items');
            if (! $request->isElectronicGiftCardOnly()) {
                $this->freeShippingService->applyToOrder(
                    $order,
                    [
                        'country_id' => $validated['delivery_address']['country_id'] ?? null,
                        'region_id' => $validated['delivery_address']['region_id'] ?? null,
                        'city_id' => $validated['delivery_address']['city_id'] ?? null,
                    ]
                );
            }

            // 8. Подарочная карта как способ оплаты
            if ($giftCard) {
                $this->orderCreationService->applyGiftCardToOrder(
                    $order,
                    $giftCard,
                    $order->total_amount
                );
            }

            // 9. Подарочный сертификат как товар → создаём карту
            $containsGiftCard = $this->orderCreationService->containsGiftCardProduct($validated['items']);
            if ($containsGiftCard) {
                foreach ($validated['items'] as $item) {
                    $product = Product::find($item['product_id']);
                    if ($product && $product->name === 'Подарочный сертификат') {
                        $nominal = $this->orderCreationService->extractGiftCardNominal($item);
                        if ($nominal) {
                            $giftCardData = $request->input('gift_card_data', []);
                            // Две штуки в корзине — два сертификата, у каждого свой код.
                            for ($i = 0; $i < max(1, (int) ($item['quantity'] ?? 1)); $i++) {
                                $this->giftCardService->createFromOrder(
                                    $order,
                                    $giftCardData,
                                    $nominal
                                );
                            }
                        }
                    }
                }

                // Карта включается и уходит получателю только после оплаты (событие OrderPaid). Если заказ уже
                // оплачен при создании (например, полностью покрыт другой картой), делаем это сразу.
                if ($order->fresh()?->isPaid()) {
                    $this->giftCardService->activatePaidOrderCards($order);
                }
            }

            // 10. Уведомления (поддерживает гостя через order->email)
            $this->sendNotifications($order, $orderClient);

            // Persist checkout choices on the same client that the admin card displays.
            $consentClient = $orderClient ?? $guestClient ?? null;
            if ($consentClient !== null) {
                app(ClientConsentService::class)->sync($consentClient, $validated, true);
            }

            DB::commit();

            // Заказ, созданный сразу оплаченным (например, полностью покрыт подарочной картой), событие OrderPaid
            // не вызывает: наблюдатель реагирует только на смену статуса. Акция «Красный конверт» выдаёт подарок здесь.
            try {
                if ($order->fresh()?->isPaid()) {
                    \App\Jobs\IssueRedEnvelopeGiftJob::dispatch((int) $order->id);
                }
            } catch (\Throwable $e) {
                Log::error('Не удалось поставить выдачу подарка «Красный конверт» в очередь', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }

            $this->orderCreationService->notifyPaidByGiftCard($order);

            // Выгружаем заказ в МойСклад сразу при создании, независимо от
            // оплаты. Асинхронно — ошибка МойСклад не должна блокировать
            // клиента. Повторно выгружается (обновляется) после оплаты через
            // SyncOrderToMoySkladAfterPayment listener на OrderPaid.
            //
            // Постановка в очередь идёт уже после DB::commit(), поэтому любое
            // исключение здесь означало бы 500 по созданному заказу: клиент
            // увидел бы ошибку и оформил заказ повторно. Гасим на месте.
            try {
                \App\Jobs\SyncOrderToMoySkladJob::dispatch($order->id);
            } catch (\Throwable $e) {
                Log::error('Не удалось поставить заказ в очередь синхронизации с МойСклад', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }

            return $this->createdOrderResponse($order, $containsGiftCard, 201);
        } catch (QueryException $e) {
            DB::rollBack();

            // Уникальный индекс — защита от двух одновременных INSERT, когда
            // оба запроса прошли проверку existingOrder выше.
            if ($idempotencyKey && $this->isIdempotencyKeyConflict($e)) {
                $existingOrder = Order::query()
                    ->where('checkout_idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingOrder) {
                    return $this->createdOrderResponse($existingOrder);
                }
            }

            Log::error('Public order creation failed', [
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'is_guest' => ! ($authUser instanceof Client),
            ]);

            return $this->errorResponse(
                'Ошибка при создании заказа. Пожалуйста, попробуйте позже.',
                500,
                ['error_details' => config('app.debug') ? $e->getMessage() : null]
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Проверьте данные заказа.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Public order creation failed', [
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'is_guest' => ! ($authUser instanceof Client),
            ]);

            return $this->errorResponse(
                'Ошибка при создании заказа. Пожалуйста, попробуйте позже.',
                500,
                [
                    'error_details' => config('app.debug') ? $e->getMessage() : null,
                ]
            );
        }
    }

    private function createdOrderResponse(Order $order, ?bool $containsGiftCard = null, int $status = 200): JsonResponse
    {
        $order->load([
            'items.product',
            'items.variant.optionValues.option',
            'items.variant.table_color',
            'promoCode',
            'giftCard',
            'address',
        ]);

        return $this->successResponse(
            'Заказ успешно создан',
            [
                'order' => $order,
                'summary' => $this->orderCreationService->getOrderSummary($order),
                'contains_gift_card_product' => $containsGiftCard
                    ?? $this->orderCreationService->containsGiftCardProduct($order->items->map(fn ($item) => [
                        'product_id' => $item->product_id,
                        'product_variant_id' => $item->product_variant_id,
                    ])->all()),
            ],
            $status
        );
    }

    private function resolveIdempotencyKey(Request $request): ?string
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));

        return preg_match(
            '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i',
            $key
        ) ? strtolower($key) : null;
    }

    private function isIdempotencyKeyConflict(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23000'
            && str_contains($exception->getMessage(), 'orders_checkout_idempotency_key_unique');
    }

    /**
     * Уведомления о заказе. Для гостя email берётся из самого заказа
     * (order->email). Telegram — только для зарегистрированных клиентов
     * с привязанным telegram_user_id.
     */
    private function sendNotifications(Order $order, ?Client $client): void
    {
        try {
            $this->orderNotificationService->notifyOrderCreated($order, $client);

            Log::info('Order notifications queued', [
                'order_id' => $order->id,
                'is_guest' => $client === null,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to queue notifications', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function successResponse(string $message, array $data = [], int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            ...$data,
        ], $status);
    }

    private function errorResponse(string $message, int $status = 400, array $extra = []): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            ...$extra,
        ], $status);
    }

    private function validationErrorResponse(array $errors): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Обнаружены ошибки при проверке товаров в корзине',
            'errors' => $errors,
        ], 422);
    }

    /**
     * Достаёт id UTM-метки из куки utm_link_id (её ставит редирект-трекер
     * /go/{slug}). Возвращает NULL, если куки нет или метка не существует.
     */
    private function resolveUtmLinkId(Request $request): ?int
    {
        $cookieValue = $request->cookie('utm_link_id');

        if (! is_numeric($cookieValue)) {
            return null;
        }

        $linkId = (int) $cookieValue;

        return \App\Models\UtmLink::whereKey($linkId)->exists() ? $linkId : null;
    }
}
