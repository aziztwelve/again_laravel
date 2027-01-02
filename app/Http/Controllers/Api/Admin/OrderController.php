<?php

namespace App\Http\Controllers\Api\Admin;

use App\Helpers\PaginationHelper;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderHistoryResource;
use App\Http\Requests\Order\AddManualDiscountRequest;
use App\Http\Requests\Order\AddOrderItemsRequest;
use App\Http\Requests\Order\CancelOrderRequest;
use App\Http\Requests\Order\CreateOrderRequest;
use App\Http\Requests\Order\UpdateOrderRequest;
use App\Http\Requests\Order\UpdateOrderStatusRequest;
use App\Models\Client;
use App\Models\Order;
use App\Models\User;
use App\Services\GiftCard\GiftCardService;
use App\Services\Notifications\OrderNotificationService;
use App\Services\Order\OrderAuthorizationService;
use App\Services\Order\OrderCreationService;
use App\Services\Order\OrderDeletionService;
use App\Services\Order\OrderFilterService;
use App\Services\Order\OrderHistoryService;
use App\Services\Order\OrderItemService;
use App\Services\Order\OrderManualDiscountService;
use App\Services\Order\OrderReceiptAmounts;
use App\Services\Order\OrderUpdateService;
use App\Services\Order\OrderValidationService;
use App\Services\PromoCode\PromoCodeValidationService;
use App\Traits\HelperTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class OrderController extends Controller
{
    use HelperTrait;

    public function __construct(
        protected OrderValidationService $orderValidationService,
        protected OrderCreationService $orderCreationService,
        protected OrderUpdateService $orderUpdateService,
        protected OrderDeletionService $orderDeletionService,
        protected OrderItemService $orderItemService,
        protected OrderAuthorizationService $orderAuthorizationService,
        protected PromoCodeValidationService $promoValidationService,
        protected OrderFilterService $orderFilterService,
        protected OrderNotificationService $orderNotificationService,
        protected \App\Services\Delivery\FreeShippingService $freeShippingService
    ) {}

    /**
     * Получить список заказов с фильтрацией
     */
    public function index(Request $request): JsonResponse
    {
        // Валидация параметров фильтрации
        $validated = $this->orderFilterService->validateFilterParams($request);

        $user = $request->user();

        $query = Order::with([
            'items.product',
            'items.variant.optionValues.option',
            'items.variant.table_color',
            'promoCode',
            'client.profile',
            'address',
            'deliveryMethod',
            'deliveryTarget',
            'assignedUser.profile',
        ]);

        // Если это клиент - показываем только его заказы
        if ($user instanceof \App\Models\Client) {
            $query->where('client_id', $user->id);
        }

        // Применяем фильтры
        $query = $this->orderFilterService->applyFilters($query, $request);

        // Применяем сортировку
        $query = $this->orderFilterService->applySorting($query, $request);

        // Пагинация
        $paginator = $query->paginate($validated['per_page'] ?? 15);

        // Получаем активные фильтры для отображения
        $activeFilters = $this->orderFilterService->getActiveFilters($request);

        $data = [
            'data' => $paginator->items(),
            'meta' => PaginationHelper::format($paginator),
            'filters' => $activeFilters,
        ];

        return $this->successResponse('Список заказов', $data);
    }

    /**
     * Получить детали заказа
     */
    public function show(Request $request, Order $order): JsonResponse
    {
        $user = $request->user();

        // Проверяем права доступа
        if (! $this->orderAuthorizationService->canView($user, $order)) {
            return $this->errorResponse('Доступ запрещён', 403);
        }

        $order->load([
            'items.product.images',
            'items.variant.images',
            'items.variant.optionValues.option', 'items.variant.table_color',
            'items.color',
            'client',
            'promoCode',
            'giftCard',
            'address',
            'deliveryMethod',
            'deliveryTarget',
            'assignedUser.profile',
            'assignedUser.roles',
        ]);

        $summary = $this->orderCreationService->getOrderSummary($order);
        $containsGiftCard = $this->orderCreationService->containsGiftCardProduct(
            $order->items->map(fn ($item) => ['product_id' => $item->product_id])->all()
        );

        return $this->successResponse('Детали заказа', [
            'order' => $order,
            'summary' => $summary,
            'contains_gift_card_product' => $containsGiftCard,
        ]);
    }

    /**
     * Создание нового заказа
     */
    public function store(CreateOrderRequest $request)
    {
        DB::beginTransaction();

        try {
            $authUser = $request->user();
            if (! $authUser) {
                return $this->errorResponse('Не авторизован', 401);
            }

            $validated = $request->validated();

            // UTM-атрибуция. Приоритет — явно выбранная метка в теле запроса
            // (менеджер указал её в форме ручного заказа). Если её нет — fallback
            // на куку utm_link_id (см. docs/tasks/utm-tracking.md, риск #3).
            if (! empty($validated['utm_link_id'])) {
                if (! \App\Models\UtmLink::whereKey((int) $validated['utm_link_id'])->exists()) {
                    unset($validated['utm_link_id']);
                }
            } else {
                $cookieUtmLinkId = $request->cookie('utm_link_id');
                if (is_numeric($cookieUtmLinkId)
                    && \App\Models\UtmLink::whereKey((int) $cookieUtmLinkId)->exists()) {
                    $validated['utm_link_id'] = (int) $cookieUtmLinkId;
                }
            }

            if ($authUser instanceof Client) {
                $validated['client_id'] = $authUser->id;
                $orderClient = $authUser;
            } elseif ($authUser instanceof User) {
                $orderClient = Client::query()
                    ->where('id', (int) $validated['client_id'])
                    ->whereNull('deleted_at')
                    ->first();

                if (! $orderClient) {
                    return $this->errorResponse('Клиент не найден', 404);
                }
            } else {
                return $this->errorResponse('Недопустимый тип учётной записи', 403);
            }

            // 2. Валидируем промокод если указан
            $promoCode = null;
            if (! empty($validated['promo_code'])) {
                $promoResult = $this->validatePromoCode($validated['promo_code'], $orderClient);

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

                //                $this->promoValidationService->logPromoCodeUsage($promoCode, $client, [
                //                    'validation_step' => 'order_creation'
                //                ]);
            }

            //  3. Валидируем подарочную карту если указана
            $giftCard = null;
            if (! empty($validated['gift_card_code'])) {
                $giftCardValidation = app(GiftCardService::class)
                    ->validate($validated['gift_card_code']);

                if (! $giftCardValidation['valid']) {
                    return $this->errorResponse(
                        $giftCardValidation['message'],
                        422
                    );
                }

                $giftCard = $giftCardValidation['gift_card'];
            }

            // 4. Валидируем позиции заказа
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

            // 4.5. Ручной заказ СДЭК приходит без тарифа: считаем его на сервере,
            // иначе доставка получилась бы бесплатной из-за отсутствия цены.
            if (($validated['delivery_data']['provider'] ?? null) === 'cdek') {
                $validated['delivery_data'] = app(\App\Services\Delivery\CdekDeliveryService::class)
                    ->completeDelivery($validated['delivery_data'], $itemsValidation['validated_items']);
            }

            // Курьер СДЭК из админки приходит без данных доставки: город и тариф берём из адреса заказа,
            // иначе модуль СДЭК не получит ни города, ни тарифа (как у заказа 41348).
            if (($validated['delivery_data']['provider'] ?? null) !== 'cdek'
                && \App\Models\DeliveryMethod::query()
                    ->where('name', $validated['delivery_method']['name'] ?? '')
                    ->where('code', 'cdek_courier')
                    ->exists()
            ) {
                $courier = app(\App\Services\Delivery\CdekDeliveryService::class)->completeCourierFromAddress(
                    is_array($validated['delivery_data'] ?? null) ? $validated['delivery_data'] : [],
                    $validated['delivery_address'] ?? [],
                    $itemsValidation['validated_items']
                );
                if (($courier['provider'] ?? null) === 'cdek') {
                    $validated['delivery_data'] = $courier;
                }
            }

            // Для Яндекс.Доставки без цены (пункт выбран на карте) цену тоже считаем на сервере.
            $yandexDelivery = app(\App\Services\Delivery\YandexDeliveryService::class)
                ->completeDelivery($validated, $itemsValidation['validated_items']);
            if ($yandexDelivery !== ($validated['delivery_data'] ?? [])) {
                $validated['delivery_data'] = $yandexDelivery;
            }

            // 5. Создаем заказ
            $order = $this->orderCreationService->createOrder($validated, $orderClient->id);

            // 6. Создаем позиции заказа с проверенными ценами
            $totals = $this->orderCreationService->createOrderItems(
                $order,
                $itemsValidation['validated_items']
            );

            // 7. Применяем промокод (если есть) и обновляем суммы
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

            // 7.5. Применяем акции (накопительные/стекируемые подарки)
            if (! empty($promotions)) {
                $this->orderCreationService->applyPromotionsToOrder($order, $promotions, $order->client_id);
            }

            // 7.55. Разовые ручные скидки менеджера: поверх всех остальных, до порога бесплатной доставки,
            // уведомления и выгрузки в МойСклад, чтобы везде ушла уже итоговая сумма.
            if (! empty($validated['manual_discounts']) && $authUser instanceof User) {
                app(OrderManualDiscountService::class)->add($order->refresh(), $validated['manual_discounts'], $authUser->id);
            }

            // 7.6. Бесплатная доставка по правилам — после промокода и акций,
            // т.к. порог сравнивается с суммой выкупа после всех скидок.
            // См. docs/tasks/free-shipping.md
            $this->freeShippingService->applyToOrder(
                $order->refresh()->load('items'),
                [
                    'country_id' => $validated['delivery_address']['country_id'] ?? null,
                    'region_id' => $validated['delivery_address']['region_id'] ?? null,
                    'city_id' => $validated['delivery_address']['city_id'] ?? null,
                ]
            );

            //  8. Применяем подарочную карту (если есть)
            $giftCardAmount = 0;
            if ($giftCard) {
                $giftCardResult = $this->orderCreationService->applyGiftCardToOrder(
                    $order,
                    $giftCard,
                    $order->total_amount
                );

                $giftCardAmount = $giftCardResult['amount_used'];
            }

            //  9. Проверяем, содержит ли заказ подарочный сертификат
            $containsGiftCard = $this->orderCreationService->containsGiftCardProduct($validated['items']);

            //  10. Если заказ содержит подарочный сертификат - создаём карту
            if ($containsGiftCard) {
                foreach ($validated['items'] as $item) {

                    $product = \App\Models\Product::find($item['product_id']);

                    if ($product && $product->name === 'Подарочный сертификат') {
                        $nominal = $this->orderCreationService->extractGiftCardNominal($item);

                        if ($nominal) {

                            $giftCardData = $request->input('gift_card_data', []);

                            // Создаём подарочную карту
                            app(\App\Services\GiftCard\GiftCardService::class)
                                ->createFromOrder(
                                    $order,
                                    $giftCardData,
                                    $nominal
                                );

                        }
                    }
                }

                // Карта включается и уходит получателю только после оплаты (событие OrderPaid). Если менеджер
                // создаёт уже оплаченный заказ, делаем это сразу.
                if ($order->fresh()?->isPaid()) {
                    app(\App\Services\GiftCard\GiftCardService::class)->activatePaidOrderCards($order);
                }
            }

            // 11. Отправляем уведомления
            $this->sendNotifications($orderClient, $order);

            DB::commit();

            // Заказ, созданный менеджером уже оплаченным, событие OrderPaid не вызывает: наблюдатель реагирует
            // только на смену статуса. Акция «Красный конверт» выдаёт подарок здесь.
            try {
                if ($order->fresh()?->isPaid()) {
                    \App\Jobs\IssueRedEnvelopeGiftJob::dispatch((int) $order->id);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('Не удалось поставить выдачу подарка «Красный конверт» в очередь', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }

            // Выгружаем заказ в МойСклад сразу при создании (в т.ч. заказ,
            // созданный менеджером в админке), независимо от оплаты.
            \App\Jobs\SyncOrderToMoySkladJob::dispatch($order->id);

            // Загружаем заказ со всеми связями для ответа
            $order->load(['items.product', 'items.variant.optionValues.option', 'items.variant.table_color', 'promoCode', 'giftCard', 'address']);

            return $this->successResponse(
                'Заказ успешно создан',
                [
                    'warning' => $this->courierWarning($order),
                    'order' => $order,
                    'summary' => $this->orderCreationService->getOrderSummary($order),
                    'contains_gift_card_product' => $containsGiftCard,
                ],
                201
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

            Log::error('Order creation failed', [
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'trace' => $e->getTraceAsString(),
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

    public function getUserOrders(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['error' => 'Пользователь не авторизован'], 401);
        }

        $client = Client::where('id', $user->id)->whereNull('deleted_at')->first();

        if (! $client) {
            return response()->json(['error' => 'Клиент не найден!'], 404);
        }

        $validated = $request->validate(['per_page' => 'sometimes|integer|min:1|max:100']);
        $perPage = $validated['per_page'] ?? 10;

        $orders = Order::with([
            'items.product.images',
            'items.variant.images',
            'items.color' => function ($sql) {
                $sql->select(['id', 'name', 'code']);
            },
            'deliveryMethod',
            'deliveryTarget',
            'address',
            'yandexOrder',
            'cdekOrder',
        ])
            ->where('client_id', $client->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'orders' => OrderHistoryResource::collection($orders->getCollection())->resolve($request),
            'pagination' => PaginationHelper::format($orders),
        ]);
    }

    /**
     * Обновление заказа
     */
    public function update(UpdateOrderRequest $request, Order $order): JsonResponse
    {
        $user = $request->user();

        if (! $this->orderAuthorizationService->canUpdate($user)) {
            return $this->errorResponse('Доступ запрещён', 403);
        }

        $data = $request->validated();
        // Доставленный заказ закрыт для правок, но комментарии оставлять можно.
        // Форма админки шлёт заказ целиком, поэтому оставляем только комментарии.
        if ($order->status === \App\Enums\OrderStatus::DELIVERED) {
            $data = array_intersect_key($data, array_flip(OrderUpdateService::COMMENT_FIELDS));
        }
        if (! $this->orderUpdateService->canUpdate($order, $data)) {
            return $this->errorResponse(
                'Невозможно редактировать заказ в текущем статусе',
                422
            );
        }
        if ($reason = $this->orderUpdateService->compositionLockedReason($order, $data)) {
            return $this->errorResponse($reason, 422);
        }
        // Пустой список позиций раньше молча игнорировался: менеджер удалял единственный товар, видел
        // «Заказ обновлён», а товар оставался. Теперь явный отказ с подсказкой (замена: сначала добавить новый).
        if (array_key_exists('items', $data) && is_array($data['items']) && $data['items'] === []) {
            return $this->errorResponse('В заказе должна остаться хотя бы одна позиция. Чтобы заменить товар, сначала добавьте новый, потом удалите старый.', 422);
        }
        if (isset($data['items']) && is_array($data['items'])
            && $problem = $this->orderUpdateService->shopGiftProblem($order, $data['items'])) {
            return $this->errorResponse($problem, 422);
        }

        // Адрес до правки — чтобы предупредить, если СДЭК не нашёл новый город.
        $addressBefore = isset($data['delivery_address'])
            ? ($order->address()->first()?->only(['country', 'city']) ?? [])
            : null;

        DB::beginTransaction();

        try {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (! $this->orderUpdateService->canUpdate($order, $data)) {
                DB::rollBack();

                return $this->errorResponse('Невозможно редактировать заказ в текущем статусе', 422);
            }
            if ($reason = $this->orderUpdateService->compositionLockedReason($order, $data)) {
                DB::rollBack();

                return $this->errorResponse($reason, 422);
            }
            if (isset($data['items']) && is_array($data['items'])
                && $problem = $this->orderUpdateService->shopGiftProblem($order, $data['items'])) {
                DB::rollBack();

                return $this->errorResponse($problem, 422);
            }
            $success = $this->orderUpdateService->update($order, $data);

            if (! $success) {
                DB::rollBack();

                return $this->errorResponse('Не удалось обновить заказ', 500);
            }

            DB::commit();

            $order->load(['items.product', 'items.variant.optionValues.option', 'items.variant.table_color', 'promoCode', 'client', 'assignedUser.profile', 'assignedUser.roles']);

            return $this->successResponse(
                'Заказ успешно обновлён',
                [
                    'warning' => $addressBefore !== null ? $this->courierWarning($order->fresh(), $addressBefore) : null,
                    'order' => $order,
                    'summary' => $this->orderCreationService->getOrderSummary($order),
                ]
            );

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to update order', ['order_id' => $order->id, 'error' => $e->getMessage()]);

            return $this->errorResponse('Ошибка при обновлении заказа', 500);
        }
    }

    /**
     * Обновление статуса заказа
     */
    public function updateStatus(UpdateOrderStatusRequest $request, Order $order): JsonResponse
    {
        DB::beginTransaction();

        try {
            $status = \App\Enums\OrderStatus::from($request->validated('status'));

            if ($status === \App\Enums\OrderStatus::CANCELLED) {
                $success = $this->orderCreationService->cancelOrder(
                    $order,
                    $request->validated('reason')
                );
            } else {
                $success = $this->orderCreationService->updateOrderStatus($order, $status);
            }

            if (! $success) {
                DB::rollBack();

                return $this->errorResponse('Не удалось обновить статус заказа', 500);
            }

            DB::commit();

            return $this->successResponse(
                'Статус заказа обновлён',
                ['order' => $order->fresh()]
            );

        } catch (\ValueError $e) {
            DB::rollBack();

            return $this->errorResponse('Невалидный статус заказа', 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to update order status', ['order_id' => $order->id, 'error' => $e->getMessage()]);

            return $this->errorResponse('Ошибка при обновлении статуса', 500);
        }
    }

    /**
     * Отмена заказа
     */
    public function cancel(CancelOrderRequest $request, Order $order): JsonResponse
    {
        $user = $request->user();

        if (! $this->orderAuthorizationService->canCancel($user, $order)) {
            return $this->errorResponse('Доступ запрещён', 403);
        }

        if (in_array($order->status, [\App\Enums\OrderStatus::DELIVERED, \App\Enums\OrderStatus::CANCELLED])) {
            return $this->errorResponse(
                'Невозможно отменить заказ в текущем статусе',
                422
            );
        }

        DB::beginTransaction();

        try {
            $success = $this->orderCreationService->cancelOrder(
                $order,
                $request->validated('reason') ?? 'Отменён клиентом'
            );

            if (! $success) {
                DB::rollBack();

                return $this->errorResponse('Не удалось отменить заказ', 500);
            }

            DB::commit();

            return $this->successResponse(
                'Заказ успешно отменён',
                ['order' => $order->fresh()]
            );

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to cancel order', ['order_id' => $order->id, 'error' => $e->getMessage()]);

            return $this->errorResponse('Ошибка при отмене заказа', 500);
        }
    }

    /**
     * Ручной возврат оплаты (кнопка «Отменить оплату» в карточке заказа).
     * Клиент отказался от покупки после оплаты — менеджер инициирует возврат
     * денег через API платёжного провайдера. При успехе заказ переводится в
     * статус «Возврат оплаты».
     *
     * См. docs/tasks/order-status-actualization.md, пункт 5.
     */
    public function refundPayment(Request $request, Order $order): JsonResponse
    {
        $user = $request->user();

        if (! $this->orderAuthorizationService->canUpdate($user)) {
            return $this->errorResponse('Доступ запрещён', 403);
        }

        if (! $order->isPaid()) {
            return $this->errorResponse('Заказ не оплачен — возврат невозможен', 422);
        }

        // Платёж, по которому ещё остались деньги к возврату (часть могла быть возвращена раньше).
        $payment = \App\Models\Payment::where('order_id', $order->id)
            ->where('status', \App\Models\Payment::STATUS_COMPLETED)
            ->orderByDesc('id')
            ->get()
            ->first(fn (\App\Models\Payment $candidate) => $candidate->refundableAmount() > 0);

        if (! $payment) {
            // Деньги по платежу уже отправлены в банк и ждут подтверждения: второй запрос только запутает.
            $waiting = \App\Models\Payment::where('order_id', $order->id)
                ->where('status', \App\Models\Payment::STATUS_COMPLETED)
                ->get()
                ->first(fn (\App\Models\Payment $candidate) => $candidate->pendingRefundAmount() > 0);
            if ($waiting) {
                return $this->errorResponse('Возврат уже отправлен в банк и ждёт подтверждения. Статус обновится сам; повторить можно, если банк откажет.', 422);
            }

            return $this->errorResponse('Не найден завершённый платёж для возврата', 422);
        }

        try {
            $refundable = $payment->refundableAmount();
            $lastRefundId = (int) $payment->refunds()->max('id');
            $success = app('payment')->refundPayment($payment, $refundable);
            $newRefund = $payment->refunds()->where('id', '>', $lastRefundId)->latest('id')->first();

            if (! $success) {
                $why = $newRefund && $newRefund->isDeclined() && filled($newRefund->failure_reason)
                    ? ' Причина: '.$newRefund->failure_reason.'.' : '';

                return $this->errorResponse(
                    $newRefund?->isDeclined()
                        ? 'Банк отклонил возврат, деньги клиенту не вернулись.'.$why.' Повторите позже.'
                        : 'Платёжный провайдер отклонил возврат',
                    422
                );
            }

            // CloudPayments записывает возврат сам. Robokassa и другие провайдеры только помечают платёж
            // возвращённым: записываем возврат здесь, чтобы он попал в «Расчёты», историю и сообщение клиенту.
            if (! $newRefund) {
                $newRefund = app(\App\Services\Payment\PaymentRefundService::class)->record(
                    $payment->fresh(),
                    $refundable,
                    \App\Models\PaymentRefund::SOURCE_API,
                    null,
                    $user->id,
                    'Отмена оплаты'
                );
            } else {
                $newRefund->update(['user_id' => $user->id, 'reason' => 'Отмена оплаты']);
            }

            $order->update(['status' => \App\Enums\OrderStatus::RETURN_PAYMENT]);

            Log::info('Payment refunded manually', [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
            ]);

            $pending = $newRefund->isPending();

            return $this->successResponse(
                $pending
                    ? 'Возврат отправлен в банк и ждёт подтверждения (по СБП это может занять несколько часов). Клиенту сообщение уйдёт, когда деньги вернутся; если банк откажет, появится задача.'
                    : 'Оплата успешно возвращена',
                ['order' => $order->fresh(), 'refund_status' => $newRefund->status]
            );
        } catch (\Exception $e) {
            Log::error('Failed to refund payment', [
                'order_id' => $order->id,
                'payment_id' => $payment->id ?? null,
                'error' => $e->getMessage(),
            ]);

            return $this->errorResponse('Ошибка при возврате оплаты: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Вернуть часть суммы платежа (кнопка «Вернуть» в блоке «Расчёты»). Деньги двигаются только по
     * нажатию менеджера, после правки заказа сами не возвращаются (решение Q1).
     *
     * С `manual = true` менеджер отмечает возврат, который уже сделан в кабинете провайдера (Q7).
     * Статус заказа не меняется: полный возврат с переводом в «Возврат оплаты» остаётся у кнопки «Отменить оплату».
     */
    public function refund(Request $request, Order $order): JsonResponse
    {
        $user = $request->user();

        if (! $this->orderAuthorizationService->canUpdate($user)) {
            return $this->errorResponse('Доступ запрещён', 403);
        }

        $data = $request->validate([
            'payment_id' => 'required|integer',
            'amount' => 'required|numeric|min:0.01|max:10000000',
            'reason' => 'nullable|string|max:255',
            'manual' => 'nullable|boolean',
        ]);

        $payment = \App\Models\Payment::query()->where('order_id', $order->id)->find($data['payment_id']);
        if (! $payment) {
            return $this->errorResponse('Платёж не найден в этом заказе', 404);
        }

        $service = app(\App\Services\Payment\PaymentRefundService::class);

        // Возврат разницы — когда «Расчёты» показывают «К возврату». С «Отгружен» сумму заказа уже не поменять,
        // поэтому там можно вернуть и без разницы: это компенсация клиенту, с обязательной причиной; в долг заказа
        // она не превращается.
        $balanceState = app(\App\Services\Order\OrderPaymentBalance::class)->forOrder($order)['state'];
        $kind = \App\Models\PaymentRefund::KIND_BALANCE;
        if ($balanceState !== 'to_refund') {
            if (! $this->orderUpdateService->isCompositionLocked($order)) {
                return $this->errorResponse('Клиенту нечего возвращать: сначала измените сумму заказа (промокод, цена, состав), тогда появится «К возврату».', 422);
            }
            if (trim((string) ($data['reason'] ?? '')) === '') {
                return $this->errorResponse('Укажите причину компенсации: она попадёт в историю заказа.', 422);
            }
            $kind = \App\Models\PaymentRefund::KIND_COMPENSATION;
        }

        try {
            if (! empty($data['manual'])) {
                $service->markManual($order, $payment, (float) $data['amount'], $user->id, $data['reason'] ?? null, $kind);
                $message = 'Возврат отмечен выполненным';
            } else {
                $refund = $service->refundViaApi($order, $payment, (float) $data['amount'], $user->id, $data['reason'] ?? null, $kind);
                $message = $refund->isPending()
                    ? 'Возврат отправлен в банк и ждёт подтверждения (по СБП это может занять несколько часов). Статус обновится сам; если банк откажет, появится задача.'
                    : 'Возврат выполнен';
            }
        } catch (\DomainException $e) {
            return $this->errorResponse($e->getMessage(), 422, [
                'manual_required' => $service->mode($payment) === 'manual',
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to refund part of a payment', [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);

            return $this->errorResponse('Ошибка при возврате: '.$e->getMessage(), 500);
        }

        $order->refresh();

        return $this->successResponse($message, [
            'payment_balance' => app(\App\Services\Order\OrderPaymentBalance::class)->forOrder($order),
            'refundable_payments' => $service->refundablePayments($order),
            'refund_status' => isset($refund) ? $refund->status : \App\Models\PaymentRefund::STATUS_COMPLETED,
        ]);
    }

    /**
     * Отправить клиенту ссылку на доплату остатка (кнопка в блоке «Расчёты»). Деньги не списываются:
     * платёж создаётся, когда клиент нажимает «Доплатить» на странице заказа.
     */
    public function requestTopup(Request $request, Order $order): JsonResponse
    {
        if (! $this->orderAuthorizationService->canUpdate($request->user())) {
            return $this->errorResponse('Доступ запрещён', 403);
        }

        $data = $request->validate(['reason' => 'nullable|string|max:255']);

        try {
            $state = app(\App\Services\Order\OrderTopupService::class)->request($order, $request->user()->id, $data['reason'] ?? null);
        } catch (\DomainException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        }

        return $this->successResponse('Ссылка на доплату отправлена клиенту', ['topup' => $state]);
    }

    /** Отозвать ссылку на доплату. */
    public function cancelTopup(Request $request, Order $order): JsonResponse
    {
        if (! $this->orderAuthorizationService->canUpdate($request->user())) {
            return $this->errorResponse('Доступ запрещён', 403);
        }

        return $this->successResponse('Ссылка на доплату отозвана', [
            'topup' => app(\App\Services\Order\OrderTopupService::class)->cancel($order),
        ]);
    }

    /**
     * Удаление заказа
     */
    public function destroy(Request $request, Order $order): JsonResponse
    {
        $user = $request->user();

        if (! $this->orderAuthorizationService->canDelete($user)) {
            return $this->errorResponse('Доступ запрещён', 403);
        }

        if (! $this->orderDeletionService->canDelete($order)) {
            return $this->errorResponse(
                'Невозможно удалить заказ в текущем статусе',
                422
            );
        }

        DB::beginTransaction();

        try {
            $success = $this->orderDeletionService->delete($order);

            if (! $success) {
                DB::rollBack();

                return $this->errorResponse('Не удалось удалить заказ', 500);
            }

            DB::commit();

            return $this->successResponse('Заказ успешно удалён');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to delete order', ['order_id' => $order->id, 'error' => $e->getMessage()]);

            return $this->errorResponse('Ошибка при удалении заказа', 500);
        }
    }

    /**
     * Добавить позиции в заказ
     */
    public function addItems(AddOrderItemsRequest $request, Order $order): JsonResponse
    {
        $user = $request->user();

        if (! $this->orderAuthorizationService->canUpdate($user)) {
            return $this->errorResponse('Доступ запрещён', 403);
        }

        if (! $this->orderItemService->canModifyItems($order)) {
            return $this->errorResponse(
                'Невозможно добавить товары в заказ с текущим статусом',
                422
            );
        }

        DB::beginTransaction();

        try {
            $result = $this->orderItemService->addItems($order, $request->validated('items'));

            if (! $result) {
                DB::rollBack();

                return $this->errorResponse('Ошибка при добавлении товаров', 500);
            }

            if (! $result['success']) {
                DB::rollBack();

                return $this->validationErrorResponse($result['errors']);
            }

            DB::commit();

            $order->load(['items.product', 'items.variant.optionValues.option', 'items.variant.table_color']);

            return $this->successResponse(
                'Товары успешно добавлены в заказ',
                [
                    'order' => $order,
                    'summary' => $this->orderCreationService->getOrderSummary($order),
                ]
            );

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to add items', ['order_id' => $order->id, 'error' => $e->getMessage()]);

            return $this->errorResponse('Ошибка при добавлении товаров', 500);
        }
    }

    /**
     * Удалить позицию из заказа
     */
    public function removeItem(Request $request, Order $order, $itemId): JsonResponse
    {
        $user = $request->user();

        if (! $this->orderAuthorizationService->canUpdate($user)) {
            return $this->errorResponse('Доступ запрещён', 403);
        }

        if (! $this->orderItemService->canModifyItems($order)) {
            return $this->errorResponse(
                'Невозможно удалить товары из заказа с текущим статусом',
                422
            );
        }

        DB::beginTransaction();

        try {
            $success = $this->orderItemService->removeItem($order, $itemId);

            if (! $success) {
                DB::rollBack();

                return $this->errorResponse(
                    'Не удалось удалить товар',
                    422
                );
            }

            DB::commit();

            $order->load(['items.product', 'items.variant.optionValues.option', 'items.variant.table_color']);

            return $this->successResponse(
                'Товар успешно удалён из заказа',
                [
                    'order' => $order,
                    'summary' => $this->orderCreationService->getOrderSummary($order),
                ]
            );

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to remove item', ['order_id' => $order->id, 'error' => $e->getMessage()]);

            return $this->errorResponse('Ошибка при удалении товара', 500);
        }
    }

    private function validatePromoCode(string $code, $client): array
    {
        // Менеджер может применять и скрытые промокоды.
        return $this->promoValidationService->validate($code, $client, true);
    }

    /**
     * Отправить клиенту шаблонное письмо с инфой о заказе.
     * Получатель: основной email клиента. Отправитель: from_address из MailSetting.
     */
    public function sendEmail(Request $request, Order $order): JsonResponse
    {
        $user = $request->user();

        if (! $this->orderAuthorizationService->canView($user, $order)) {
            return $this->errorResponse('Доступ запрещён', 403);
        }

        $order->loadMissing([
            'items.product.images',
            'items.variant.images',
            'items.color',
            'client.profile',
            'address',
            'deliveryMethod',
            'deliveryTarget',
            'promoCode',
            'promotion',
        ]);

        $email = $order->client?->notificationEmail();
        if (! $email) {
            return $this->errorResponse('У клиента не указан email', 422);
        }

        try {
            $this->applyMailSettings();
        } catch (\Throwable $e) {
            Log::error('Mail settings not configured', ['error' => $e->getMessage()]);
            return $this->errorResponse('Настройки почты не сконфигурированы', 500);
        }

        $profile = $order->client?->profile;
        // По примеру InSales — только имя в "Здравствуйте, {имя}!", без фамилии.
        $customerName = $profile?->first_name
            ?: $order->first_name
            ?: null;

        $receipt = app(OrderReceiptAmounts::class)->forOrder($order);

        $discountLabel = $order->promoCode?->code
            ?? $order->promotion?->name
            ?? null;

        $address = $order->address;
        $deliveryAddress = null;
        if ($address) {
            $deliveryAddress = trim(implode(', ', array_filter([
                $address->country,
                $address->region,
                $address->city,
                $address->address,
            ])));
        }

        $deliveryMethodName = $order->deliveryMethod?->name ?? $order->legacy_delivery_method ?? null;
        $deliveryTargetName = $order->deliveryTarget?->name ?? null;
        $deliveryMethodLine = $deliveryMethodName && $deliveryTargetName && $deliveryMethodName !== $deliveryTargetName
            ? "{$deliveryMethodName} ({$deliveryTargetName})"
            : ($deliveryMethodName ?: $deliveryTargetName);

        $paymentMethodLabels = [
            // Актуальные коды (после нормализации)
            'card_ru' => 'Оплата картами РФ, TPay, СБП',
            'cloudpayments_tpay' => 'T-Pay',
            'cloudpayments_sbp' => 'СБП',
            'cloudpayments_sberpay' => 'SberPay',
            'cloudpayments_mirpay' => 'Mir Pay',
            'sberpay' => 'SberPay, рассрочка, иностранная карта',
            'yandex_pay' => 'Яндекс Пэй и Сплит',
            'yandex_pay_split' => 'Яндекс Сплит',
            'robokassa' => 'Оплата SberPay, иностранная карта, Рассрочка Подели',
            'cash_on_delivery' => 'Наличными или картой при получении',
            'pickup_payment' => 'Оплата в точке самовывоза',
            'podeli' => 'Подели',
            'robokassa_mokka' => 'Robokassa X Мокка',
            'robokassa_yandex_split' => 'Robokassa X Яндекс Сплит',
            // Легаси-коды
            'card' => 'Оплата картой РФ',
            'yookassa' => 'Оплата картой РФ',
            'online' => 'Оплата картой РФ',
            'split' => 'Яндекс Пэй и Сплит',
            'cash' => 'Наличными или картой при получении',
            'cod' => 'Наличными или картой при получении',
            'sbp' => 'SberPay, рассрочка, иностранная карта',
            'bank_transfer' => 'Оплата картой РФ',
        ];
        $paymentMethodLabel = $order->payment_method
            ? ($paymentMethodLabels[$order->payment_method] ?? $order->payment_method)
            : null;

        $paymentStatusLabel = method_exists($order->payment_status, 'label')
            ? $order->payment_status->label()
            : (string) $order->payment_status;

        $frontendUrl = rtrim((string) config('app.frontend_url'), '/');
        $viewOrderUrl = $order->view_token && $frontendUrl
            ? $frontendUrl.'/orders/'.$order->view_token
            : null;

        $messengerLinks = [];
        if ($order->view_token) {
            $telegramBot = config('services.messenger_deeplinks.telegram_bot');
            $messengerLinks[] = [
                'label' => 'Telegram',
                'url' => 'tg://resolve?domain='.$telegramBot.'&start='.$order->view_token,
            ];
        }

        try {
            $subject = 'Заказ № '.($order->order_number ?? $order->id);

            Mail::send(
                'emails.order-receipt',
                [
                    'order' => $order,
                    'customerName' => $customerName,
                    'itemPrices' => $receipt['prices'],
                    'subtotal' => $receipt['subtotal'],
                    'discountAmount' => $receipt['discount'],
                    'discountLabel' => $discountLabel,
                    'deliveryAddress' => $deliveryAddress,
                    'deliveryMethodLine' => $deliveryMethodLine,
                    'paymentMethodLabel' => $paymentMethodLabel,
                    'paymentStatusLabel' => $paymentStatusLabel,
                    'viewOrderUrl' => $viewOrderUrl,
                    'messengerLinks' => $messengerLinks,
                    'shopName' => config('app.name'),
                    'shopUrl' => $frontendUrl ?: config('app.url'),
                    'contactPhone' => '+7 999 117-88-88',
                ],
                function ($message) use ($email, $subject) {
                    $message->to($email)->subject($subject);
                }
            );

            Log::info('Order receipt email sent', [
                'order_id' => $order->id,
                'to' => $email,
                'by_user_id' => $user?->id,
            ]);

            return $this->successResponse('Письмо отправлено на '.$email);
        } catch (\Throwable $e) {
            Log::error('Failed to send order receipt email', [
                'order_id' => $order->id,
                'to' => $email,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Не удалось отправить письмо: '.$e->getMessage(), 500);
        }
    }

    /**
     * Отправка уведомлений о заказе
     */
    private function sendNotifications($client, Order $order): void
    {
        try {
            $this->orderNotificationService->notifyOrderCreated($order, $client);

            Log::info('Order notifications queued', ['order_id' => $order->id]);

        } catch (\Exception $e) {
            Log::error('Failed to queue notifications', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Успешный ответ
     */
    private function successResponse(string $message, array $data = [], int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            ...$data,
        ], $status);
    }

    /** Предупреждение о заявке СДЭК для курьерского заказа. Сам заказ из-за него не отклоняется. */
    private function courierWarning(Order $order, ?array $addressBefore = null): ?string
    {
        try {
            if ($order->loadMissing('deliveryMethod')->deliveryMethod?->code !== 'cdek_courier') {
                return null;
            }

            return app(\App\Services\Delivery\CdekDeliveryService::class)->courierWarning($order, $addressBefore);
        } catch (\Throwable $exception) {
            Log::warning('CDEK: courier warning was not built', ['order_id' => $order->id, 'error' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * Ответ с ошибкой
     */
    private function errorResponse(string $message, int $status = 400, array $extra = []): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            ...$extra,
        ], $status);
    }

    /**
     * Дублировать заказ: копируем все поля, позиции и адрес доставки.
     * История, логи, бонусы и платёжные данные не копируются. Скидка по промокоду остаётся и считается его использованием.
     * Новый заказ получает статус "new", payment_status = "pending".
     */
    public function duplicate(Order $order): JsonResponse
    {
        // Генерируем уникальный view_token
        do {
            $viewToken = bin2hex(random_bytes(16));
        } while (Order::where('view_token', $viewToken)->exists());

        // Поля, которые НЕ копируем
        $exclude = [
            'id', 'order_number', 'view_token',
            'status', 'payment_status',
            'payment_id', 'paid_at',
            'tracking_number',
            'created_at', 'updated_at',
            // Данные выгрузки в МойСклад принадлежат исходному заказу: копия получит свои.
            'moysklad_order_uuid', 'moysklad_synced_at', 'moysklad_demand_uuid', 'moysklad_paymentin_uuid',
            'reservation_expires_at',
        ];

        // Используем getRawOriginal() чтобы получить сырые значения из БД
        // без cast-преобразований (иначе JSON-поля типа legacy_meta превратятся
        // в PHP-массивы и MySQL выбросит "Array to string conversion").
        $raw = collect($order->getRawOriginal())
            ->except($exclude)
            ->toArray();

        // Поля с cast 'array' копируем как данные: готовая JSON-строка из getRawOriginal() кодировалась
        // бы второй раз, и код пункта выдачи в копии становился нечитаемым (заказы 40439, 41040).
        foreach (['delivery_data', 'legacy_meta'] as $jsonField) {
            if (array_key_exists($jsonField, $raw)) {
                $raw[$jsonField] = $order->{$jsonField};
            }
        }

        $raw['status']         = 'new';
        $raw['payment_status'] = 'pending';
        $raw['view_token']     = $viewToken;
        $raw['source']         = 'admin_copy';
        // Новый срок брони, иначе копия сразу попадёт под автоотмену неоплаченных заказов.
        $raw['reservation_expires_at'] = now()->addHours((int) config('abandoned_order.reservation_hours', 2));
        // Временный уникальный плейсхолдер (NOT NULL constraint),
        // сразу после INSERT перезаписываем на реальный id.
        $raw['order_number']   = 'TMP-' . bin2hex(random_bytes(8));

        $newOrder = Order::create($raw);

        // Устанавливаем order_number = id (как в OrderCreationService)
        $newOrder->forceFill(['order_number' => (string) $newOrder->id])->save();

        // Копируем позиции заказа
        foreach ($order->items as $item) {
            $newOrder->items()->create([
                'product_id'         => $item->product_id,
                'product_variant_id' => $item->product_variant_id,
                'color_id'           => $item->color_id,
                'quantity'           => $item->quantity,
                'price'              => $item->price,
                'discount'           => $item->discount,
                'manual_discount'    => $item->manual_discount,
                'is_gift'            => $item->is_gift,
                'promotion_id'       => $item->promotion_id,
                'legacy_name'        => $item->legacy_name,
                'legacy_sku'         => $item->legacy_sku,
                'purchase_price'     => $item->purchase_price,
            ]);
        }

        // Разовая ручная скидка действует только в своём заказе: в копии возвращаем цены и итог без неё.
        if ($order->items->contains(fn ($item) => (float) $item->manual_discount > 0)) {
            app(OrderManualDiscountService::class)->strip($newOrder);
            $newOrder->updateTotalAmount();
        }

        // Скидка промокода перешла в копию, значит код использован и ею: иначе после отмены исходного заказа
        // клиент применил бы его ещё раз.
        app(\App\Services\Order\OrderUsageService::class)->retakePromoCode($newOrder);

        // Копируем адрес доставки
        if ($order->address) {
            $newOrder->address()->create(
                collect($order->address->toArray())
                    ->except(['id', 'order_id', 'created_at', 'updated_at'])
                    ->toArray()
            );
        }

        // Пишем в историю обоих заказов
        $historyService = app(OrderHistoryService::class);
        $historyService->logCopiedFrom($newOrder, $order);
        $historyService->logCopiedTo($order, $newOrder);

        // Копия должна попасть в МойСклад (резерв товара), как и обычный заказ.
        \App\Jobs\SyncOrderToMoySkladJob::dispatch($newOrder->id);

        return response()->json([
            'success' => true,
            'message' => 'Заказ скопирован',
            'order'   => [
                'id'           => $newOrder->id,
                'order_number' => $newOrder->order_number,
            ],
            // Копия переносит данные доставки как есть. Если в исходном заказе не был выбран пункт выдачи
            // (старые заказы), заявку в службу доставки по копии создать не получится (заказ 41706).
            'warning' => $this->pickupPointWarning($newOrder),
        ]);
    }

    /** Предупреждение менеджеру, если у заказа с доставкой в пункт выдачи не выбран сам пункт; иначе null. */
    private function pickupPointWarning(Order $order): ?string
    {
        $code = (string) $order->loadMissing('deliveryMethod')->deliveryMethod?->code;
        if (! in_array($code, ['cdek_pickup', 'cdek_postamat', 'yandex_pickup'], true)) {
            return null;
        }

        $delivery = is_array($order->delivery_data) ? $order->delivery_data : [];
        if (filled($delivery['pvz']['code'] ?? $delivery['pvz_code'] ?? $delivery['pvz']['id'] ?? null)) {
            return null;
        }

        return 'В копии не выбран пункт выдачи: в исходном заказе его не было. Откройте блок «Доставка» → «Редактировать» → «Выбрать на карте», выберите пункт и сохраните, иначе заявку в службу доставки создать не получится.';
    }

    /**
     * Добавить «ручную» скидку к заказу. Скидки стекаются — повторный вызов
     * с другим discount_id просто добавит её к уже применённым (не заменит).
     *
     * Логика стекинга и порядок (auto → ручные stack → промокод по своему
     * discount_behavior) инкапсулированы в {@see OrderDiscountService}.
     */
    public function applyDiscount(Request $request, Order $order): JsonResponse
    {
        $request->validate(['discount_id' => 'required|exists:discounts,id']);

        if ($this->orderUpdateService->isCompositionLocked($order)) {
            return response()->json([
                'success' => false,
                'message' => OrderUpdateService::COMPOSITION_LOCKED_MESSAGE,
            ], 422);
        }
        $totalBefore = (float) $order->total_amount;

        $discount = \App\Models\Discount::find($request->discount_id);
        if (! $discount || ! $discount->isValid()) {
            return response()->json(['success' => false, 'message' => 'Скидка недоступна или истекла'], 400);
        }

        try {
            $service = app(\App\Services\Order\OrderDiscountService::class);

            // Уже применена — отдадим осмысленное сообщение, но не падаем.
            if ($order->appliedDiscounts()->where('discounts.id', $discount->id)->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => "Скидка «{$discount->name}» уже применена к заказу",
                ], 409);
            }

            // Не привязываем скидку, которая в реальности даст 0 ₽:
            // - discount_type='specific' без привязанных товаров,
            // - 'category' без подходящих категорий,
            // - либо та же Discount, что уже работает как auto на всех применимых позициях.
            $reason = $service->checkApplicabilityReason($order, $discount);
            if ($reason !== null) {
                return response()->json([
                    'success' => false,
                    'message' => $reason,
                ], 422);
            }

            $service->attach($order, $discount);

            $fresh = $order->fresh();
            app(\App\Services\Order\OrderRecalculationService::class)->logBalanceChange($fresh, $totalBefore);
            app(OrderHistoryService::class)->logUpdated(
                $order,
                ['total_amount' => null],
                ['total_amount' => $fresh->total_amount, 'discount_applied' => $discount->name]
            );

            return response()->json([
                'success'  => true,
                'message'  => "Скидка «{$discount->name}» применена",
                'discount' => ['id' => $discount->id, 'name' => $discount->name],
            ]);
        } catch (\Throwable $e) {
            Log::error('applyDiscount failed', [
                'order_id' => $order->id,
                'error'    => $e->getMessage(),
                'line'     => $e->getLine(),
            ]);
            return response()->json(['success' => false, 'message' => 'Ошибка при применении скидки'], 500);
        }
    }

    /**
     * Снять ручную скидку с заказа.
     *  - если передан query/body параметр discount_id → снимем только эту;
     *  - без параметра → снимем все ручные скидки (legacy «снять всё»).
     * После снятия авто-скидки и промокод переприменяются автоматически.
     */
    public function removeDiscount(Request $request, Order $order): JsonResponse
    {
        if ($this->orderUpdateService->isCompositionLocked($order)) {
            return response()->json([
                'success' => false,
                'message' => OrderUpdateService::COMPOSITION_LOCKED_MESSAGE,
            ], 422);
        }
        $totalBefore = (float) $order->total_amount;

        try {
            $service = app(\App\Services\Order\OrderDiscountService::class);
            $recalculation = app(\App\Services\Order\OrderRecalculationService::class);
            $discountId = $request->input('discount_id');

            if ($discountId) {
                $ok = $service->detach($order, (int) $discountId);
                if (! $ok) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Скидка не была применена к заказу',
                    ], 404);
                }
                $recalculation->logBalanceChange($order->fresh(), $totalBefore);
                return response()->json(['success' => true, 'message' => 'Скидка снята']);
            }

            $service->detachAll($order);
            $recalculation->logBalanceChange($order->fresh(), $totalBefore);
            return response()->json(['success' => true, 'message' => 'Все скидки сняты']);
        } catch (\Throwable $e) {
            Log::error('removeDiscount failed', [
                'order_id' => $order->id,
                'error'    => $e->getMessage(),
            ]);
            return response()->json(['success' => false, 'message' => 'Ошибка при снятии скидки'], 500);
        }
    }

    /** Добавить разовую ручную скидку: название, значение, % или ₽. Действует только в этом заказе. */
    public function addManualDiscount(AddManualDiscountRequest $request, Order $order): JsonResponse
    {
        return $this->changeManualDiscounts($request, $order, [
            'add_manual_discounts' => [$request->validated()],
            'manual_discount_user_id' => $request->user()?->id,
        ], 'Скидка добавлена');
    }

    /** Снять разовую ручную скидку этого заказа. */
    public function removeManualDiscount(Request $request, Order $order, int $discount): JsonResponse
    {
        if (! $order->manualDiscounts()->whereKey($discount)->exists()) {
            return $this->errorResponse('Такой скидки в заказе нет', 404);
        }

        return $this->changeManualDiscounts($request, $order, ['remove_manual_discount_id' => $discount], 'Скидка снята');
    }

    /** Через общий путь правки заказа: доставка, история, расчёты и МойСклад пересчитываются как обычно. */
    private function changeManualDiscounts(Request $request, Order $order, array $change, string $message): JsonResponse
    {
        if (! $this->orderAuthorizationService->canUpdate($request->user())) {
            return $this->errorResponse('Доступ запрещён', 403);
        }

        DB::beginTransaction();

        $order = Order::query()->lockForUpdate()->findOrFail($order->id);
        if ($this->orderUpdateService->isCompositionLocked($order)) {
            DB::rollBack();

            return $this->errorResponse(OrderUpdateService::COMPOSITION_LOCKED_MESSAGE, 422);
        }
        // update() ловит ошибки сам и возвращает false: частичный пересчёт откатываем.
        if (! $this->orderUpdateService->update($order, $change)) {
            DB::rollBack();

            return $this->errorResponse('Не удалось изменить скидку заказа', 500);
        }

        DB::commit();

        return $this->successResponse($message, ['total_amount' => (float) $order->fresh()->total_amount]);
    }

    /**
     * Ответ с ошибками валидации
     */
    private function validationErrorResponse(array $errors): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Обнаружены ошибки при проверке товаров в корзине',
            'errors' => $errors,
        ], 422);
    }
}
