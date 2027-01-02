<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\TrafficChannel;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\CdekOrder;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Payment;
use App\Jobs\CreateCdekOrderJob;
use App\Services\Delivery\CdekDeliveryService;
use App\Services\Order\OrderAuthorizationService;
use App\Services\Order\OrderCreationService;
use App\Services\Order\OrderCustomFieldsService;
use App\Services\Order\OrderDiscountService;
use App\Services\Order\OrderPaymentBalance;
use App\Services\Order\OrderReceiptAmounts;
use App\Services\Order\OrderUpdateService;
use App\Services\Payment\PaymentRefundService;
use App\Services\Traffic\TrafficSourceClassifier;
use App\Services\Delivery\YandexDeliveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class OrderViewController extends Controller
{
    public function __construct(
        protected OrderAuthorizationService $orderAuthorizationService,
        protected OrderCreationService $orderCreationService,
        protected OrderCustomFieldsService $orderCustomFieldsService,
        protected OrderDiscountService $orderDiscountService,
    ) {}

    /**
     * Агрегированные данные заказа для страницы просмотра.
     * Возвращает order + все связанные сущности и виджеты (history, payments, neighbors, ...).
     */
    public function show(Request $request, Order $order): JsonResponse
    {
        $user = $request->user();

        if (! $this->orderAuthorizationService->canView($user, $order)) {
            return $this->errorResponse('Доступ запрещён', 403);
        }

        $order->load([
            'items.product.images',
            'items.variant.images',
            'items.variant.optionValues.option',
            'items.variant.table_color',
            'items.color',
            'client.profile',
            'promoCode',
            'appliedDiscount',
            'appliedDiscounts',
            'manualDiscounts',
            'promotion',
            'giftCard',
            'address',
            'deliveryMethod',
            'deliveryTarget',
            'deliveryZone',
            'deliveryDate',
            'lead',
            'history.user.roles',
            'payments',
            'tasks.status',
            'tasks.priority',
            'tasks.assignee.profile',
            'assignedUser.profile',
            'assignedUser.roles',
            'yandexOrder.statusEvents',
            'cdekOrder.statusEvents',
        ]);

        // Payload событий СДЭК не используется на фронте и может быть большим.
        $order->cdekOrder?->statusEvents?->makeHidden('payload');

        // Доля разовой скидки нужна правке позиций: там показывается цена до неё.
        $order->items->each->makeVisible('manual_discount');

        $summary = $this->orderCreationService->getOrderSummary($order);

        // Auto-скидки (от привязки Product↔Discount), сгруппированные по discount_id.
        // Пишем прямо в order, чтобы фронт получил их вместе с applied_discounts (ручные).
        $autoDiscounts = $this->orderDiscountService->getAutoDiscountsSummary($order);
        $order->setAttribute('auto_discounts', $autoDiscounts);
        $order->setAttribute('tier_discounts', $this->orderDiscountService->getTierDiscountsSummary($order));

        // Дедупликация: если ручная скидка ID совпадает с auto-скидкой,
        // не показываем её отдельно (она уже учтена как auto и не стекается
        // повторно — см. OrderDiscountService::applyManualDiscountsStacked).
        // Чтобы UI не рисовал две одинаковые строки и не показывал бесполезную
        // кнопку «Снять» для уже не работающей записи.
        $autoIds = array_flip(array_map(fn ($d) => (int) $d['id'], $autoDiscounts));
        if (! empty($autoIds) && $order->relationLoaded('appliedDiscounts')) {
            $filtered = $order->appliedDiscounts->filter(
                fn ($d) => ! isset($autoIds[(int) $d->id])
            )->values();
            $order->setRelation('appliedDiscounts', $filtered);
        }

        $client = $order->client;
        $clientStats = null;
        if ($client) {
            $clientStats = [
                'orders_count' => $client->orders()->count(),
                // Свои деньги: сумма заказов без части, оплаченной сертификатом.
                'orders_total' => (float) $client->orders()->sum('total_amount'),
                // Сертификатом: списания по заказам клиента минус возвраты при отмене.
                'gift_card_total' => (float) \App\Models\GiftCard\GiftCardTransaction::query()
                    ->whereIn('order_id', $client->orders()->select('id'))
                    ->whereIn('type', ['usage', 'refund'])
                    ->selectRaw("COALESCE(SUM(CASE WHEN type = 'usage' THEN amount ELSE -amount END), 0) as total")
                    ->value('total'),
            ];
        }

        // prev/next по id (можно поменять на created_at, если нужно)
        $prevId = Order::where('id', '<', $order->id)
            ->orderByDesc('id')
            ->value('id');
        $nextId = Order::where('id', '>', $order->id)
            ->orderBy('id')
            ->value('id');

        $frontendUrl = rtrim((string) config('app.frontend_url'), '/');
        $viewOrderUrl = $order->view_token && $frontendUrl
            ? $frontendUrl.'/orders/'.$order->view_token
            : null;

        return $this->successResponse('Просмотр заказа', [
            'order' => $order,
            'view_order_url' => $viewOrderUrl,
            'summary' => $summary,
            'client_stats' => $clientStats,
            'history' => $this->formatHistory($order),
            'payments' => $this->formatPayments($order),
            // Печать товарного чека: цены до скидки и сама скидка.
            'receipt' => app(OrderReceiptAmounts::class)->forOrder($order),
            // Срок, выбранный покупателем в чекауте («5–6 дней» или интервал Яндекса).
            'delivery_term' => $order->deliveryTerm(),
            // Трек и статус из кабинета Почты России для блока «Доставка».
            'pochta_shipment' => \App\Models\PochtaShipment::query()->active()->where('order_id', $order->id)->first()?->append('post_status_label')
                ->only(['barcode', 'state', 'post_status', 'post_status_label', 'post_operation', 'post_operation_at', 'batch_name']),
            // Блок «Расчёты»: оплачено, возвращено, итог, к доплате или к возврату (деньги не двигает).
            'payment_balance' => app(OrderPaymentBalance::class)->forOrder($order),
            'refundable_payments' => app(PaymentRefundService::class)->refundablePayments($order),
            // Доплата: ссылка клиенту на оплату остатка.
            'topup' => app(\App\Services\Order\OrderTopupService::class)->state($order),
            // С «Отгружен» состав и сумма заказа закрыты для правок (решение Q4).
            'composition_locked' => app(OrderUpdateService::class)->isCompositionLocked($order),
            'tasks' => $this->formatTasks($order),
            'custom_fields' => $this->orderCustomFieldsService->forOrder($order),
            'viewed_products' => [],  // TODO: трекинг просмотров клиента
            'source' => $this->formatSource($order),
            'neighbors' => [
                'prev_id' => $prevId,
                'next_id' => $nextId,
            ],
            'similar_clients' => $this->getSimilarClients($client),
        ]);
    }

    /**
     * Ручная выгрузка заказа в МойСклад (кнопка в карточке заказа): для заказов, которые
     * не ушли автоматически — копии, импортированные, упавшие по ошибке. Работает синхронно,
     * чтобы менеджер сразу увидел результат или текст ошибки.
     */
    public function syncMoySklad(Request $request, Order $order): JsonResponse
    {
        if (! $this->orderAuthorizationService->canUpdate($request->user())) {
            return $this->errorResponse('Доступ запрещён', 403);
        }
        if (! \App\Services\MoySklad\MoySkladSettings::isConfigured()) {
            return $this->errorResponse('Интеграция МойСклад не настроена.', 422);
        }

        try {
            (new \App\Jobs\SyncOrderToMoySkladJob($order->id))->handle();
        } catch (\Throwable $e) {
            return $this->errorResponse('Не удалось выгрузить заказ в МойСклад: '.$e->getMessage(), 422);
        }

        return $this->successResponse('Заказ выгружен в МойСклад.', ['order' => $order->fresh()]);
    }

    /** Ручное создание/повторное получение статуса заявки Яндекс.Доставки. */
    public function createYandexDelivery(Request $request, Order $order, YandexDeliveryService $service): JsonResponse
    {
        if (! $this->orderAuthorizationService->canView($request->user(), $order)) {
            return $this->errorResponse('Доступ запрещён', 403);
        }
        if (! str_starts_with((string) $order->deliveryMethod?->code, 'yandex_')) {
            return $this->errorResponse('Для заказа не выбрана Яндекс.Доставка.', 422);
        }

        $yandexOrder = $order->yandexOrder()->firstOrCreate([], [
            'request_id' => (string) Str::uuid(),
            'delivery_type' => $order->delivery_data['delivery_type'] ?? 'courier',
            'tariff_code' => $order->delivery_data['tariff_code'] ?? null,
            'offer_id' => $order->delivery_data['offer_id'] ?? null,
            'pvz_id' => $order->delivery_data['pvz']['id'] ?? null,
            'price' => $order->delivery_data['price'] ?? null,
            'status' => 'CREATED',
            'internal_status' => 'created',
        ]);
        if ($yandexOrder->claim_id) {
            $service->sync($yandexOrder);
            return $this->successResponse('Статус заявки обновлён.', ['yandex_order' => $yandexOrder->fresh()]);
        }

        $result = $service->createOrder($order, $yandexOrder);
        if (! $result['successful']) {
            return $this->errorResponse('Не удалось создать заявку Яндекс.Доставки.', 422, $result['data']);
        }
        return $this->successResponse('Заявка Яндекс.Доставки создана.', ['yandex_order' => $yandexOrder->fresh()]);
    }

    public function cancelYandexDelivery(Request $request, Order $order, YandexDeliveryService $service): JsonResponse
    {
        if (! $this->orderAuthorizationService->canView($request->user(), $order)) {
            return $this->errorResponse('Доступ запрещён', 403);
        }
        $yandexOrder = $order->yandexOrder;
        if (! $yandexOrder?->claim_id) return $this->errorResponse('Заявка Яндекс.Доставки ещё не создана.', 422);

        // Отмена в Яндексе обрабатывается асинхронно. Пока она находится в
        // обработке, повторный POST не должен инициировать ещё одну реальную
        // отмену заявки.
        if ($yandexOrder->cancel_state === 'requested') {
            $service->sync($yandexOrder);
            return $this->successResponse('Отмена уже отправлена в Яндекс.Доставку. Статус заявки обновлён.', [
                'yandex_order' => $yandexOrder->fresh(),
            ]);
        }

        if (in_array($yandexOrder->internal_status, ['courier_assigned', 'picked_up'], true) && ! $request->boolean('force')) {
            return $this->errorResponse('Курьер уже назначен или забрал заказ. Отмена может быть платной — подтвердите действие менеджера.', 409, ['requires_manager_confirmation' => true]);
        }

        $result = $service->cancelRequest($yandexOrder->claim_id, $order->id);
        if (! $result['successful']) return $this->errorResponse('Яндекс не подтвердил отмену.', 422, $result['data']);
        $yandexOrder->update(['cancel_state' => 'requested']);
        $service->sync($yandexOrder->fresh());
        return $this->successResponse('Отмена заявки отправлена в Яндекс.Доставку.');
    }

    public function createCdekDelivery(Request $request, Order $order): JsonResponse
    {
        if (! $this->orderAuthorizationService->canView($request->user(), $order)) {
            return $this->errorResponse('Доступ запрещён', 403);
        }
        if (! str_starts_with((string) $order->deliveryMethod?->code, 'cdek_')) {
            return $this->errorResponse('Для заказа не выбрана доставка СДЭК.', 422);
        }
        if (! $order->isPaid()) {
            return $this->errorResponse('Заявка СДЭК создаётся только после успешной оплаты.', 422);
        }

        $cdekOrder = CdekOrder::firstOrCreate(['order_id' => $order->id], [
            'external_order_number' => CdekOrder::externalNumberFor($order),
            'delivery_type' => $order->delivery_data['delivery_type'] ?? 'courier',
            'delivery_mode' => $order->delivery_data['delivery_mode'] ?? null,
            'tariff_code' => $order->delivery_data['tariff_code'] ?? 0,
            'price' => $order->delivery_data['price'] ?? null,
            'currency' => $order->delivery_data['currency'] ?? 'RUB',
            'pvz_code' => $order->delivery_data['pvz']['code'] ?? null,
            'creation_state' => 'NEW',
        ]);

        $service = app(CdekDeliveryService::class);

        // Отклонённую заявку (телефон, габариты…) можно отправить заново, когда
        // причина устранена: сначала проверяем данные, затем убираем отклонённую
        // заявку у СДЭК и создаём новую.
        if ($cdekOrder->creation_state === 'INVALID') {
            $service->applyDefaultTariff($order);
            $error = $service->readinessError($order) ?? $service->parcelFitError($order);
            if ($error) {
                $cdekOrder->update(['last_error' => $error]);
                return $this->errorResponse($error, 422, ['cdek_order' => $cdekOrder->fresh()]);
            }
            $this->discardRejectedCdekRequest($cdekOrder, $service);
            $cdekOrder = $cdekOrder->fresh();
        } elseif ($cdekOrder->cdek_uuid) {
            $service->sync($cdekOrder);
            return $this->successResponse('Статус заявки СДЭК обновлён.', ['cdek_order' => $cdekOrder->fresh()]);
        }
        if (in_array($cdekOrder->creation_state, ['QUEUED', 'ACCEPTED'], true) || $cdekOrder->request_uuid) {
            return $this->successResponse('Заявка СДЭК уже отправлена и ожидает обработки.', ['cdek_order' => $cdekOrder]);
        }

        // Проверяем данные до постановки в очередь: иначе job падал в воркере,
        // а менеджер после нажатия кнопки не видел ни ошибки, ни изменений
        // (типичный случай — legacy-заказ с пустым delivery_data).
        $service->applyDefaultTariff($order);
        if ($error = $service->readinessError($order)) {
            $cdekOrder->update(['last_error' => $error]);
            return $this->errorResponse($error, 422, ['cdek_order' => $cdekOrder->fresh()]);
        }

        // Фиксируем постановку до dispatch: повторные клики или запросы не
        // создадут новую заявку, пока СДЭК обрабатывает первую.
        // Тариф мог посчитаться только сейчас (курьер без тарифа, заказ 42461): запись заявки создана раньше
        // с пустым тарифом и ценой, обновляем её из данных доставки заказа.
        $delivery = is_array($order->delivery_data) ? $order->delivery_data : [];
        $cdekOrder->update(array_filter([
            'tariff_code' => $delivery['tariff_code'] ?? null,
            'price' => $delivery['price'] ?? null,
            'delivery_mode' => $delivery['delivery_mode'] ?? null,
            'delivery_type' => $delivery['delivery_type'] ?? null,
        ], fn ($value) => $value !== null) + ['creation_state' => 'QUEUED', 'last_error' => null]);
        CreateCdekOrderJob::dispatch($order->id);

        return $this->successResponse('Заявка СДЭК поставлена в очередь на создание.', ['cdek_order' => $cdekOrder->fresh()]);
    }

    /**
     * PDF печатных документов СДЭК (накладная/ШК). Ссылки СДЭК требуют
     * OAuth и не открываются из браузера напрямую — скачиваем на сервере и
     * отдаём прокси-ответом (inline PDF).
     */
    private function cdekPrintResponse(Request $request, Order $order, string $kind): Response|JsonResponse
    {
        if (! $this->orderAuthorizationService->canView($request->user(), $order)) {
            return $this->errorResponse('Доступ запрещён', 403);
        }
        $cdekOrder = $order->cdekOrder;
        if (! $cdekOrder?->cdek_uuid) return $this->errorResponse('Заявка СДЭК ещё не создана.', 422);

        $service = app(CdekDeliveryService::class);
        try {
            $pdf = $kind === 'barcode' ? $service->printBarcodePdf($cdekOrder) : $service->printWaybillPdf($cdekOrder);
        } catch (\InvalidArgumentException $exception) {
            return $this->errorResponse($exception->getMessage(), 422);
        }
        if ($pdf === null) return $this->errorResponse('СДЭК не вернул документ.', 422);

        $prefix = $kind === 'barcode' ? 'cdek-shk' : 'cdek-nakladnaya';
        $filename = $prefix.'-order-'.($order->order_number ?: $order->id).'.pdf';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }

    public function cdekWaybill(Request $request, Order $order): Response|JsonResponse
    {
        return $this->cdekPrintResponse($request, $order, 'waybill');
    }

    public function cdekBarcode(Request $request, Order $order): Response|JsonResponse
    {
        return $this->cdekPrintResponse($request, $order, 'barcode');
    }

    public function cancelCdekDelivery(Request $request, Order $order, CdekDeliveryService $service): JsonResponse
    {
        if (! $this->orderAuthorizationService->canView($request->user(), $order)) {
            return $this->errorResponse('Доступ запрещён', 403);
        }
        $cdekOrder = $order->cdekOrder;
        if (! $cdekOrder?->cdek_uuid) return $this->errorResponse('Заявка СДЭК ещё не создана.', 422);

        try {
            $result = $service->cancel($cdekOrder);
        } catch (\InvalidArgumentException $exception) {
            return $this->errorResponse($exception->getMessage(), 422);
        }
        if (! $result['successful']) {
            // Заявки уже нет на стороне СДЭК (удалена/истекла) — локальную
            // запись всё равно чистим, чтобы можно было создать новую.
            $notFound = collect(data_get($result, 'data.requests.*.errors.*.code'))
                ->contains('v2_entity_not_found');
            if (! $notFound) {
                return $this->errorResponse('СДЭК не подтвердил удаление заявки.', 422, $result['data'] ?? []);
            }

            $this->resetCdekOrder($cdekOrder);
            return $this->successResponse('Заявка не найдена на стороне СДЭК — локальная запись очищена.');
        }

        $this->resetCdekOrder($cdekOrder);

        return $this->successResponse('Заявка СДЭК удалена.');
    }

    /**
     * Убирает отклонённую заявку у СДЭК и сбрасывает локальную запись. Отказ
     * удаления не мешает повторной отправке: отклонённая заявка у СДЭК не действует.
     */
    private function discardRejectedCdekRequest(CdekOrder $cdekOrder, CdekDeliveryService $service): void
    {
        if ($cdekOrder->cdek_uuid) {
            try {
                $result = $service->cancel($cdekOrder);
                if (! $result['successful']) {
                    \Illuminate\Support\Facades\Log::info('CDEK: rejected request was not deleted on the CDEK side', [
                        'order_id' => $cdekOrder->order_id, 'status' => $result['status'] ?? null,
                    ]);
                }
            } catch (\InvalidArgumentException) {
                // Заявка у СДЭК не создавалась — удалять нечего.
            }
        }

        $this->resetCdekOrder($cdekOrder);
    }

    /**
     * Сбрасывает локальную заявку СДЭК в состояние «не создана»: запись
     * сохраняется (order_id и external_order_number — UNIQUE, soft-delete
     * заблокировал бы повторное создание), события статусов удаляются.
     */
    private function resetCdekOrder(CdekOrder $cdekOrder): void
    {
        $cdekOrder->statusEvents()->delete();
        $cdekOrder->fill([
            'cdek_uuid' => null,
            'cdek_number' => null,
            'request_uuid' => null,
            'creation_state' => 'NEW',
            'status_code' => null,
            'status_name' => null,
            'internal_status' => null,
            'tracking_url' => null,
            'last_synced_at' => null,
            'last_error' => null,
        ])->save();
    }

    /**
     * Ищет клиентов с совпадающими данными: телефон, email или ФИО.
     * Используется для блока «Похожие клиенты» на странице заказа.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getSimilarClients(?Client $client): array
    {
        if (! $client) {
            return [];
        }

        $profile = $client->profile;
        $email = $client->email ? mb_strtolower(trim($client->email)) : null;
        $phone = $profile?->phone;
        $firstName = $profile?->first_name ? mb_strtolower(trim($profile->first_name)) : null;
        $lastName = $profile?->last_name ? mb_strtolower(trim($profile->last_name)) : null;
        $middleName = $profile?->middle_name ? mb_strtolower(trim($profile->middle_name)) : null;

        $normalizedPhone = $phone ? preg_replace('/\D+/', '', $phone) : null;
        if ($normalizedPhone === '') {
            $normalizedPhone = null;
        }

        if (! $email && ! $normalizedPhone && (! $firstName || ! $lastName)) {
            return [];
        }

        $candidates = Client::query()
            ->with('profile')
            ->where('id', '!=', $client->id)
            ->where(function ($q) use ($email, $normalizedPhone, $firstName, $lastName) {
                if ($email) {
                    $q->orWhereRaw('LOWER(email) = ?', [$email]);
                }
                if ($normalizedPhone) {
                    $q->orWhereHas('profile', function ($pq) use ($normalizedPhone) {
                        $pq->whereRaw(
                            "REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', '') = ?",
                            [$normalizedPhone],
                        );
                    });
                }
                if ($firstName && $lastName) {
                    $q->orWhereHas('profile', function ($pq) use ($firstName, $lastName) {
                        $pq->whereRaw('LOWER(TRIM(first_name)) = ?', [$firstName])
                            ->whereRaw('LOWER(TRIM(last_name)) = ?', [$lastName]);
                    });
                }
            })
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return $candidates->map(function (Client $c) use ($email, $normalizedPhone, $firstName, $lastName, $middleName) {
            $matchedBy = [];

            $cEmail = $c->email ? mb_strtolower(trim($c->email)) : null;
            if ($email && $cEmail === $email) {
                $matchedBy[] = 'email';
            }

            $cPhone = $c->profile?->phone;
            $cNormalizedPhone = $cPhone ? preg_replace('/\D+/', '', $cPhone) : null;
            if ($normalizedPhone && $cNormalizedPhone === $normalizedPhone) {
                $matchedBy[] = 'phone';
            }

            if ($firstName && $lastName && $c->profile) {
                $sameFirst = mb_strtolower(trim((string) $c->profile->first_name)) === $firstName;
                $sameLast = mb_strtolower(trim((string) $c->profile->last_name)) === $lastName;
                if ($sameFirst && $sameLast) {
                    if ($middleName) {
                        $cMiddle = mb_strtolower(trim((string) $c->profile->middle_name));
                        if ($cMiddle === $middleName) {
                            $matchedBy[] = 'name';
                        }
                    } else {
                        $matchedBy[] = 'name';
                    }
                }
            }

            $fullName = trim(implode(' ', array_filter([
                $c->profile?->last_name,
                $c->profile?->first_name,
                $c->profile?->middle_name,
            ])));

            return [
                'id' => $c->id,
                'email' => $c->email,
                'phone' => $cPhone,
                'full_name' => $fullName,
                'matched_by' => $matchedBy,
            ];
        })
            ->filter(fn ($row) => ! empty($row['matched_by']))
            ->values()
            ->all();
    }

    /**
     * Возвращает историю заказа в формате для фронтенда:
     *   id, action, description, created_at, user: { id, name, role }
     * Роль — name первой роли пользователя (или null, если ролей нет).
     */
    private function formatHistory(Order $order): array
    {
        return $order->history()
            ->with('user.roles')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(function ($entry) {
                $user = $entry->user;
                $role = $user?->roles->first();

                return [
                    'id' => $entry->id,
                    'action' => $entry->action,
                    'description' => $entry->description ?? $entry->comment,
                    'created_at' => $entry->created_at,
                    'user' => $user ? [
                        'id' => $user->id,
                        'name' => $user->get_full_name() ?: ($user->email ?? null),
                        'role' => $role?->name,
                    ] : null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Формирует компактный массив задач заказа для правого блока на странице просмотра.
     */
    private function formatTasks(Order $order): array
    {
        // Невыполненные сверху (новые первыми), выполненные — в конце списка.
        return $order->tasks
            ->sort(fn ($a, $b) => [(bool) $a->completed_at, -$a->id] <=> [(bool) $b->completed_at, -$b->id])
            ->map(function ($task) {
                $assignee = $task->assignee;
                return [
                    'id' => $task->id,
                    'title' => $task->title,
                    'description' => $task->description,
                    'due_date' => $task->due_date,
                    'completed_at' => $task->completed_at,
                    'is_overdue' => $task->isOverdue(),
                    'status' => $task->status,
                    'priority' => $task->priority,
                    'assignee' => $assignee ? [
                        'id' => $assignee->id,
                        'name' => data_get($assignee, 'profile.full_name') ?: $assignee->email,
                        'email' => $assignee->email,
                    ] : null,
                ];
            })
            ->values()
            ->all();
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

    /**
     * Список для виджета «Платежи»: попытки оплаты платёжных систем (таблица `payments`)
     * и перенесённые записи старых заказов (таблица `order_payments`) в одном формате.
     * Служебные данные провайдера (provider_data) наружу не отдаём.
     */
    private function formatPayments(Order $order): array
    {
        $gateway = Payment::query()
            ->where('order_id', $order->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (Payment $payment) => [
                'id' => 'gateway-' . $payment->id,
                'provider' => $payment->provider,
                'provider_label' => $payment->provider_label,
                'status' => $payment->status,
                'status_label' => $payment->status_label,
                'refund_label' => $payment->refund_label,
                'amount' => $payment->amount,
                'error_message' => $payment->error_message,
                'provider_payment_id' => $payment->provider_payment_id,
                'created_at' => $payment->created_at,
            ]);

        $legacy = $order->payments->map(function (OrderPayment $payment) {
            // В перенесённых записях «оплачен» называется paid.
            $status = $payment->status === 'paid' ? OrderPayment::STATUS_COMPLETED : $payment->status;

            return [
                'id' => 'legacy-' . $payment->id,
                'provider' => $payment->payment_provider,
                'provider_label' => match ($payment->payment_provider) {
                    'cloudpayments', 'cloudpayment' => 'CloudPayments',
                    default => $payment->payment_provider ?: $payment->payment_method,
                },
                'status' => $status,
                'status_label' => match ($status) {
                    OrderPayment::STATUS_COMPLETED => 'Оплачен',
                    OrderPayment::STATUS_PENDING => 'Ожидает оплаты',
                    OrderPayment::STATUS_FAILED => 'Не прошёл',
                    OrderPayment::STATUS_REFUNDED => 'Возвращён',
                    default => $status,
                },
                'refund_label' => null,
                'amount' => $payment->amount,
                'error_message' => null,
                'provider_payment_id' => $payment->payment_id,
                'created_at' => $payment->processed_at ?? $payment->created_at,
            ];
        });

        return $gateway->concat($legacy->all())->values()->all();
    }

    /**
     * Блок «Источник» карточки заказа. Параметры UTM берутся из самого заказа, а если там
     * пусто (заказы до того, как параметры метки стали копироваться), — из метки заказа.
     */
    private function formatSource(Order $order): array
    {
        $link = $order->utm_link_id
            ? $order->utmLink()->withTrashed()->with('channel')->first()
            : null;
        $fromLink = $link?->orderUtmAttributes() ?? [];

        // У заказов из InSales в utm_source лежит название источника («Яндекс»), а сами метки — в адресе входа.
        $fromLanding = $order->landing_last
            ? app(TrafficSourceClassifier::class)->utmFromUrl($order->landing_last)
            : null;

        $utm = [];
        foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'] as $key) {
            $utm[$key] = $fromLanding !== null
                ? ($fromLanding[$key] ?? null)
                : ($order->{$key} ?: ($fromLink[$key] ?? null));
        }

        return [
            'channel' => TrafficChannel::tryFrom((string) $order->traffic_channel)?->label(),
            'subchannel' => $order->traffic_subchannel,
            'referrer_domain' => $order->referrer_domain,
            'utm_link' => $link ? trim($link->name.($link->channel ? ' ('.$link->channel->name.')' : '')) : null,
            ...$utm,
            'ip_address' => $order->ip_address,
            'user_agent' => $order->user_agent,
        ];
    }
}
