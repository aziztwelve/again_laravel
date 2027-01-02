<?php

namespace App\Services\Order;

use App\Enums\OrderStatus;
use App\Models\Client;
use App\Models\DeliveryMethod;
use App\Models\Order;
use App\Support\CountryName;
use App\Models\PromoCode;
use App\Services\PromoCode\PromoCodeValidationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrderUpdateService
{
    public function __construct(
        protected OrderHistoryService $historyService,
        protected PromoCodeValidationService $promoValidationService,
        protected OrderValidationService $orderValidationService,
        protected OrderCustomFieldsService $customFieldsService,
        protected \App\Services\Delivery\FreeShippingService $freeShippingService,
    ) {}

    /**
     * Обновить данные заказа
     */
    public function update(Order $order, array $data): bool
    {
        try {
            // Снимок отслеживаемых полей для diff'а истории
            $originalSnapshot = [
                'status' => $order->status,
                'payment_status' => $order->payment_status,
                'payment_method' => $order->payment_method,
                'total_amount' => $order->total_amount,
                'delivery_method_id' => $order->delivery_method_id,
                'delivery_cost' => $order->delivery_cost,
                'delivery_cost_manual' => (bool) $order->delivery_cost_manual,
                'notes' => $order->notes,
                'seller_comment' => $order->seller_comment,
                'assigned_user_id' => $order->assigned_user_id,
            ];
            // Снимок адреса, получателя, пункта выдачи, позиций и промокода
            $detailsBefore = $this->historyService->detailsSnapshot($order);
            // Состояние, от которого зависят правила бесплатной доставки (до правок).
            $freeShippingBefore = $this->freeShippingFingerprint($order);
            // Что из заказа уже лежит в МойСклад (до правок).
            $moyskladBefore = $this->moyskladFingerprint($order);
            $tracksBefore = $this->moyskladTracks($order);
            // Поля напрямую обновляемые в таблице orders
            $allowedFields = [
                'notes',
                'seller_comment',
                'client_id',
                'status',
                'payment_status',
                'payment_method',
                'source',
                'delivery_method_id',
                'delivery_date',
                'delivery_comment',
            ];

            $filteredData = array_intersect_key(
                array_filter($data, fn ($value) => $value !== null && $value !== ''),
                array_flip($allowedFields)
            );

            // Стоимость доставки правит менеджер (в том числе в ручных заказах).
            // Явное значение (в т.ч. 0) записываем как есть; без него при смене
            // способа доставки сбрасываем прежнюю стоимость: тариф старого способа
            // к новому не относится, а убрать её иначе было нечем.
            $deliveryMethodChanged = isset($filteredData['delivery_method_id'])
                && (int) $filteredData['delivery_method_id'] !== (int) $order->delivery_method_id;
            if (array_key_exists('delivery_cost', $data)) {
                $filteredData['delivery_cost'] = max(0, round((float) ($data['delivery_cost'] ?? 0), 2));
                $filteredData['delivery_cost_original'] = null;
                $filteredData['free_shipping_rule_id'] = null;
            } elseif ($deliveryMethodChanged) {
                $filteredData['delivery_cost'] = 0;
                $filteredData['delivery_cost_original'] = null;
                $filteredData['free_shipping_rule_id'] = null;
            }

            // «Платная доставка»: менеджер берёт сумму, даже если положена бесплатная (экспресс).
            // Новая стоимость или новый способ без этой пометки её снимают. Нулевую сумму не фиксируем,
            // иначе доставка осталась бы бесплатной и после того, как правило перестанет подходить.
            if (array_key_exists('delivery_cost_manual', $data)
                || array_key_exists('delivery_cost', $filteredData)) {
                $cost = (float) ($filteredData['delivery_cost'] ?? $order->delivery_cost ?? 0);
                $filteredData['delivery_cost_manual'] = (bool) ($data['delivery_cost_manual'] ?? false) && $cost > 0;
            }

            // Комментарий продавца обрабатываем отдельно: разрешаем пустую строку/null
            // (очистить комментарий), чего array_filter выше не позволяет.
            if (array_key_exists('seller_comment', $data)) {
                $sellerComment = $data['seller_comment'];
                $filteredData['seller_comment'] = ($sellerComment === '' || $sellerComment === null)
                    ? null
                    : (string) $sellerComment;
            }

            // Прикреплённый менеджер обрабатывается отдельно: разрешаем явный null
            // (открепить менеджера от заказа), чего array_filter выше не позволяет.
            if (array_key_exists('assigned_user_id', $data)) {
                $assignedId = $data['assigned_user_id'];
                $filteredData['assigned_user_id'] = ($assignedId === '' || $assignedId === null)
                    ? null
                    : (int) $assignedId;
            }

            // Дата оплаты редактируется вручную в админке. Разрешаем явный null
            // (сбросить дату), чего array_filter выше не позволяет.
            if (array_key_exists('paid_at', $data)) {
                $paidAt = $data['paid_at'];
                $filteredData['paid_at'] = ($paidAt === '' || $paidAt === null)
                    ? null
                    : $this->formatDeliveryDate($paidAt);
            }

            // Автоматическая синхронизация paid_at со сменой статуса оплаты:
            //  - переключили на «Оплачено» и paid_at в запросе не пришла,
            //    а у заказа её ещё нет → ставим текущее время.
            //  - переключили обратно (не «paid») и paid_at в запросе не пришла →
            //    очищаем дату оплаты.
            // Если фронт явно прислал paid_at в этом же запросе — уважаем его значение.
            if (
                array_key_exists('payment_status', $filteredData)
                && ! array_key_exists('paid_at', $data)
            ) {
                $newStatus = $filteredData['payment_status'];
                if ($newStatus instanceof \App\Enums\PaymentStatus) {
                    $newStatus = $newStatus->value;
                }
                $oldStatus = $originalSnapshot['payment_status'];
                if ($oldStatus instanceof \App\Enums\PaymentStatus) {
                    $oldStatus = $oldStatus->value;
                }

                if ($newStatus !== $oldStatus) {
                    if ($newStatus === 'paid') {
                        if (empty($order->paid_at)) {
                            $filteredData['paid_at'] = now()->format('Y-m-d H:i:s');
                        }
                    } else {
                        $filteredData['paid_at'] = null;
                    }
                }
            }

            // Определяем delivery_method_id по имени если пришёл объект delivery_method
            if (! isset($filteredData['delivery_method_id']) && isset($data['delivery_method']['name'])) {
                $method = DeliveryMethod::where('name', $data['delivery_method']['name'])->first();
                if ($method) {
                    $filteredData['delivery_method_id'] = $method->id;
                }
            }

            // Тариф, индекс и отделение Почты России относятся только к своему способу доставки. При смене
            // способа убираем их, иначе заявка СДЭК уходила с тарифом Почты (ONLINE_PARCEL).
            if (data_get($order->delivery_data, 'provider') === 'pochta'
                && isset($filteredData['delivery_method_id'])
                && (int) $filteredData['delivery_method_id'] !== (int) $order->delivery_method_id) {
                $order->delivery_data = null;
                $filteredData['delivery_data'] = null;
            }

            // Пункт выдачи, выбранный на карте: пишем в delivery_data.pvz в том же виде,
            // что и при оформлении заказа (CDEK — код/тип/адрес, Яндекс — id/адрес).
            if (! empty($data['pvz_code'])) {
                $filteredData['delivery_data'] = $this->applyPickupPoint($order, $data);
            }

            // Обновляем контактные данные клиента если переданы
            if (isset($data['user']) && is_array($data['user'])) {
                $this->updateClientContactInfo($order, $data['user']);
            }

            // Обработка адреса доставки и/или получателя.
            // Получатель хранится в той же таблице order_addresses (см. migration),
            // поэтому пишем единым updateOrCreate, чтобы не плодить лишние строки.
            $hasAddress = isset($data['delivery_address']) && is_array($data['delivery_address']);
            $hasRecipient = isset($data['recipient']) && is_array($data['recipient']);

            if ($hasAddress) {
                // Если delivery_date есть на верхнем уровне, но нет в delivery_address — добавляем
                if (isset($data['delivery_date']) && ! isset($data['delivery_address']['delivery_date'])) {
                    $data['delivery_address']['delivery_date'] = $data['delivery_date'];
                }

                // Извлекаем delivery_date из delivery_address если есть
                if (array_key_exists('delivery_date', $data['delivery_address'])) {
                    $filteredData['delivery_date'] = $this->formatDeliveryDate($data['delivery_address']['delivery_date']);
                }
            }

            // Адрес до правки — чтобы понять, изменилось ли место доставки.
            $addressBefore = $hasAddress ? ($order->address()->first()?->only(['country', 'city', 'address', 'postal_code']) ?? []) : [];

            if ($hasAddress || $hasRecipient) {
                $this->updateDeliveryAddress(
                    $order,
                    $data['delivery_address'] ?? [],
                    $data['recipient'] ?? []
                );
            }

            if (isset($data['items'])) {
                $this->updateOrderItems($order, $data['items']);
            }

            // Курьер СДЭК: после правки города/адреса данные для модуля СДЭК (код города, тариф)
            // должны соответствовать новому адресу, иначе модуль берёт старый город или не находит его.
            if ($hasAddress && ! isset($filteredData['delivery_data'])) {
                $courierData = $this->syncCdekCourierDelivery($order, $filteredData, $data['delivery_address']);
                if ($courierData !== null) {
                    $filteredData['delivery_data'] = $courierData;
                }
            }

            // Почта России: после правки города или адреса прежний индекс недействителен,
            // а он уходит в МойСклад и на посылку.
            if ($hasAddress && ! array_key_exists('delivery_data', $filteredData)) {
                $pochtaData = $this->syncPochtaDelivery($order, $addressBefore, $data['delivery_address']);
                if ($pochtaData !== null) {
                    $filteredData['delivery_data'] = $pochtaData;
                }
            }

            // Кастомные поля заказа («Поля заказа»): часть колонок, часть legacy_meta.
            if (isset($data['custom_fields']) && is_array($data['custom_fields'])) {
                $this->customFieldsService->update($order, $data['custom_fields']);
            }

            // Обработка промокода — привязка/снятие.
            // Сравниваем только если ключ promo_code пришёл в data, чтобы не сбросить
            // купон при PATCH-обновлении других полей.
            if (array_key_exists('promo_code', $data)) {
                $this->applyPromoCodeChange($order, $data['promo_code'] ?: null);
            }

            // Разовые ручные скидки: добавить или снять (OrderController::addManualDiscount / removeManualDiscount).
            if (! empty($data['add_manual_discounts'])) {
                app(OrderManualDiscountService::class)->add($order->refresh(), $data['add_manual_discounts'], $data['manual_discount_user_id'] ?? null);
            }
            if (! empty($data['remove_manual_discount_id'])) {
                app(OrderManualDiscountService::class)->remove($order->refresh(), (int) $data['remove_manual_discount_id']);
            }

            // Готовые скидки из списка: добавить, снять одну или все (OrderController::applyDiscount / removeDiscount).
            if (! empty($data['attach_discount_id'])) {
                $this->resolveDiscountService()->attach($order->refresh(), \App\Models\Discount::findOrFail($data['attach_discount_id']));
                $order->refresh();
            }
            if (! empty($data['detach_discount_id'])) {
                $this->resolveDiscountService()->detach($order->refresh(), (int) $data['detach_discount_id']);
                $order->refresh();
            }
            if (! empty($data['detach_all_discounts'])) {
                $this->resolveDiscountService()->detachAll($order->refresh());
                $order->refresh();
            }

            $reopening = $order->status === OrderStatus::CANCELLED
                && ($filteredData['status'] ?? null) === OrderStatus::NEW->value;
            if ($reopening) {
                // A fresh deadline prevents an old unpaid order being cancelled immediately.
                if ($order->payment_status !== \App\Enums\PaymentStatus::PAID) {
                    $filteredData['reservation_expires_at'] = now()->addHours((int) config('abandoned_order.reservation_hours', 2));
                }
                // При отмене деньги вернулись на сертификат: списываем их снова, иначе заказ остался бы с ним бесплатно.
                if (! app(\App\Services\GiftCard\GiftCardService::class)->holdForOrder($order)) {
                    throw new \RuntimeException(self::GIFT_CARD_SPENT_MESSAGE);
                }
            }

            $order->update($filteredData);

            // Промокод и акции: отменённый заказ их не занимает, возвращённый в работу занимает снова.
            if ($originalSnapshot['status'] !== OrderStatus::CANCELLED && $order->status === OrderStatus::CANCELLED) {
                app(OrderUsageService::class)->release($order);
                app(\App\Services\GiftCard\GiftCardService::class)->releaseForOrder($order);
            } elseif ($reopening) {
                app(OrderUsageService::class)->retake($order);
            }

            if ($reopening && $order->moysklad_demand_uuid) {
                \App\Jobs\RestoreOrderStockInMoySkladJob::dispatch($order->id)->afterCommit();
            }

            // Карточка заказа меняет статус через общий inline-update endpoint,
            // минуя OrderController::updateStatus(). При ручном переходе в
            // cancelled всё равно нужно вернуть уже списанный demand.
            $statusBeforeUpdate = $originalSnapshot['status'];
            $statusAfterUpdate = $order->status;
            if (
                $statusAfterUpdate === OrderStatus::CANCELLED
                && $statusBeforeUpdate !== OrderStatus::CANCELLED
                && $order->moysklad_demand_uuid
            ) {
                \App\Jobs\ReturnOrderStockToMoySkladJob::dispatch($order->id);
            }

            // Пересчёт бесплатной доставки: состав заказа, промокод, способ
            // доставки/оплаты или сама цена доставки могли измениться, а порог
            // сравнивается с актуальной суммой выкупа. Убрали половину товаров —
            // доставка снова становится платной (см. docs/tasks/free-shipping.md).
            // С «Отгружен» сумма заказа не меняется (Q4): правка адреса, пункта выдачи или способа оплаты
            // у отгруженного заказа не должна заново применять правила бесплатной доставки.
            if (! in_array($originalSnapshot['status'], self::COMPOSITION_LOCKED_STATUSES, true)) {
                $this->recalculateFreeShipping($order, $data, $freeShippingBefore);
            }

            // Пишем в историю diff отслеживаемых полей
            $order->refresh();
            $updatedSnapshot = [
                'status' => $order->status,
                'payment_status' => $order->payment_status,
                'payment_method' => $order->payment_method,
                'total_amount' => $order->total_amount,
                'delivery_method_id' => $order->delivery_method_id,
                'delivery_cost' => $order->delivery_cost,
                'delivery_cost_manual' => (bool) $order->delivery_cost_manual,
                'notes' => $order->notes,
                'seller_comment' => $order->seller_comment,
                'assigned_user_id' => $order->assigned_user_id,
            ];
            $this->historyService->logUpdated($order, $originalSnapshot, $updatedSnapshot);
            $this->historyService->logDetails($order, $detailsBefore, $this->historyService->detailsSnapshot($order));
            // Изменился итог оплаченного заказа: записываем, сколько доплатить или вернуть (деньги не двигаем).
            app(OrderRecalculationService::class)->logBalanceChange($order, (float) $originalSnapshot['total_amount']);
            // Правка закрыла остаток: ссылка на доплату больше не нужна, снимаем метку.
            app(OrderTopupService::class)->closeIfSettled($order->fresh());
            // После правки сертификата хватает на весь заказ: платить нечего, заказ оплачен.
            $order->settleByGiftCard();

            // Если заказ уже выгружен в МойСклад: полная выгрузка нужна, только когда реально изменилось
            // то, что хранится в документе, — она заодно возвращает туда статус сайта. Если менялись лишь
            // треки, отправляем только их.
            if ($order->moysklad_order_uuid) {
                if ($this->moyskladFingerprint($order) !== $moyskladBefore) {
                    \App\Jobs\SyncOrderToMoySkladJob::dispatch($order->id)->afterCommit();
                } elseif ($this->moyskladTracks($order) !== $tracksBefore) {
                    \App\Jobs\PushOrderTracksToMoySkladJob::dispatch($order->id)->afterCommit();
                }
            }

            Log::info('Order updated', [
                'order_id' => $order->id,
                'updated_fields' => array_keys($filteredData),
            ]);

            return true;

        } catch (\Exception $e) {
            Log::error('Failed to update order', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Обновить контактную информацию клиента заказа
     */
    private function updateClientContactInfo(Order $order, array $userData): void
    {
        $clientId = $order->client_id;

        if (! $clientId) {
            return;
        }

        $client = Client::find($clientId);

        if (! $client) {
            return;
        }

        $updateData = array_filter([
            'first_name' => $userData['first_name'] ?? null,
            'last_name'  => $userData['last_name'] ?? null,
            'phone'      => $userData['phone'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        if (! empty($updateData)) {
            $client->update($updateData);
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
     * Обновить адрес доставки заказа
     */
    /**
     * Собирает delivery_data с выбранным пунктом выдачи, сохраняя прочие данные доставки.
     */
    private function applyPickupPoint(Order $order, array $data): array
    {
        $current = is_array($order->delivery_data) ? $order->delivery_data : [];
        $coordinates = $data['pvz_coordinates'] ?? null;
        $address = $data['pvz_address'] ?? null;

        if (($data['pvz_provider'] ?? ($current['provider'] ?? null)) === 'cdek') {
            $type = strtoupper((string) ($data['pvz_type'] ?? 'PVZ')) === 'POSTAMAT' ? 'POSTAMAT' : 'PVZ';

            return array_merge($current, [
                'provider' => 'cdek',
                'delivery_type' => $type === 'POSTAMAT' ? 'postamat' : 'pickup',
                'pvz' => [
                    'code' => $data['pvz_code'],
                    'type' => $type,
                    'address' => $address,
                    'coordinates' => $coordinates,
                ],
            ]);
        }

        return array_merge($current, [
            'provider' => 'yandex',
            'delivery_type' => 'pickup',
            'pvz' => array_filter([
                'id' => $data['pvz_code'],
                'address' => $address,
                'coordinates' => $coordinates,
            ], fn ($value) => $value !== null),
        ]);
    }

    /**
     * Данные доставки для курьера СДЭК по новому адресу заказа или null, если заказ не «СДЭК: Курьерская доставка».
     */
    private function syncCdekCourierDelivery(Order $order, array $filteredData, array $address): ?array
    {
        $methodId = $filteredData['delivery_method_id'] ?? $order->delivery_method_id;
        if (DeliveryMethod::query()->whereKey($methodId)->value('code') !== 'cdek_courier') {
            return null;
        }
        if (trim((string) ($address['city'] ?? '')) === '') {
            return null;
        }

        try {
            $current = is_array($order->delivery_data) ? $order->delivery_data : [];
            $cdek = app(\App\Services\Delivery\CdekDeliveryService::class);

            return $cdek->completeCourierFromAddress($current, $address, $cdek->courierQuoteItems($order));
        } catch (\Throwable $exception) {
            Log::warning('OrderUpdate: CDEK courier data was not refreshed', [
                'order_id' => $order->id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Новые delivery_data и индекс заказа с Почтой России после правки адреса, или null,
     * если заказ не Почтой или место доставки не менялось.
     */
    private function syncPochtaDelivery(Order $order, array $before, array $after): ?array
    {
        $current = is_array($order->delivery_data) ? $order->delivery_data : [];
        if (($current['provider'] ?? null) !== 'pochta') {
            return null;
        }

        $result = app(\App\Services\Delivery\PochtaDeliveryService::class)->adjustToAddress($current, $before, $after);
        if ($result === null) {
            return null;
        }

        $order->address()->update(['postal_code' => $result['postal_code']]);

        return $result['delivery'];
    }

    private function updateDeliveryAddress(Order $order, array $addressData, array $recipientData = []): void
    {
        $payload = [];

        // Обновляем только те поля, которые реально пришли в запросе,
        // чтобы пустой recipient не затирал существующего получателя и наоборот.
        if (! empty($addressData)) {
            // Ту же страну, присланную в другом виде, не переписываем: иначе заказ считался бы изменённым.
            $country = $addressData['country'] ?? null;
            $stored = $order->address()->value('country');
            $country = filled($stored) && CountryName::same($stored, $country) ? $stored : CountryName::fromInput($country);

            $payload += [
                'country' => $country,
                'region' => $addressData['region'] ?? null,
                'city' => $addressData['city'] ?? null,
                'postal_code' => $addressData['postal_code'] ?? null,
                'address' => $addressData['address'] ?? null,
                'entrance' => $addressData['entrance'] ?? null,
                'floor' => $addressData['floor'] ?? null,
                'delivery_comment' => $addressData['delivery_comment'] ?? null,
                'delivery_date' => $this->formatDeliveryDate($addressData['delivery_date'] ?? null),
                'buyer_comment' => $addressData['buyer_comment'] ?? null,
            ];
        }

        if (! empty($recipientData)) {
            $payload += [
                'recipient_first_name' => $recipientData['first_name'] ?? null,
                'recipient_last_name' => $recipientData['last_name'] ?? null,
                'recipient_middle_name' => $recipientData['middle_name'] ?? null,
                'recipient_phone' => $recipientData['phone'] ?? null,
            ];
        }

        if (empty($payload)) {
            return;
        }

        $order->address()->updateOrCreate(
            ['order_id' => $order->id],
            $payload
        );
    }

    /**
     * Обновить товары в заказе.
     *
     * Логика «удалить и пересоздать» опасна для импортированных заказов:
     * у их позиций product_id = null (товар по SKU не разрешился), и любой
     * пустой/некорректный $items ранее затирал валидные данные. Поэтому:
     *
     *   1) Если на вход пришёл пустой массив (после фильтрации) — НЕ трогаем
     *      существующие позиции. PUT с пустыми items ничем не отличается от
     *      PUT без items, кроме как ошибкой клиента.
     *   2) Принимаем legacy-позиции с legacy_sku/legacy_name, чтобы можно
     *      было редактировать импортированные заказы, не теряя данные.
     */
    private function updateOrderItems(Order $order, array $items): void
    {
        // Отбрасываем мусор: позиция должна иметь либо product_id, либо
        // хотя бы legacy_sku/legacy_name (импортированные заказы), и
        // положительное quantity.
        $valid = array_values(array_filter(
            $items,
            function ($item) {
                if (! is_array($item)) {
                    return false;
                }
                $hasProduct = ! empty($item['product_id']);
                $hasLegacy = ! empty($item['legacy_sku']) || ! empty($item['legacy_name']);
                $qty = (int) ($item['quantity'] ?? 0);

                return ($hasProduct || $hasLegacy) && $qty > 0;
            }
        ));

        // Защита: пустой/полностью невалидный массив НЕ должен сносить позиции.
        if (empty($valid)) {
            Log::warning('OrderUpdate: items payload is empty/invalid, skipping items wipe', [
                'order_id' => $order->id,
                'received_count' => count($items),
            ]);

            return;
        }

        // Позиции, которые уже были в заказе: их цену не пересчитываем (менеджер мог задать её
        // вручную, а в старых заказах скидка уже могла закончиться). Старые строки обновляем на месте
        // и узнаём по id; без id (старая админка) — по товару и модификации. Так подарок и платная
        // позиция одного товара не путаются, а признак подарка и промо-акция не теряются.
        $previous = $order->items()->get();
        $consumed = [];

        $newCatalogItemIds = [];

        foreach ($valid as $item) {
            $variantId = $item['product_variant_id'] ?? $item['variant_id'] ?? null;
            $price = $item['price'];
            $discount = 0.0;
            $manualShare = 0.0;

            $existing = $this->matchPreviousItem($previous, $item, $variantId, $consumed);
            $wantGift = array_key_exists('is_gift', $item) ? (bool) $item['is_gift'] : null;
            $giftReason = trim((string) ($item['gift_reason'] ?? ''));
            $quantity = (int) $item['quantity'];

            if ($existing) {
                $consumed[$existing->id] = true;
                $wasGift = (bool) $existing->is_gift;
                $isPromoGift = $wasGift && $existing->promotion_id !== null;
                // Подарок акции остаётся подарком, что бы ни прислала админка: им управляет акция.
                $isGift = $isPromoGift ? true : ($wantGift ?? $wasGift);
                $catalogPriced = false;
                $promotionId = $isGift ? $existing->promotion_id : null;

                if ($isGift) {
                    // Подарок остаётся подарком: 0 ₽, без скидок, с привязкой к акции.
                    $price = 0;
                    if (! $isPromoGift) {
                        // Подарок от магазина: остаток списывается по разнице количества (для нового подарка полностью).
                        $this->adjustShopGiftStock($existing->product_id, $existing->product_variant_id, $quantity - ($wasGift ? (int) $existing->quantity : 0));
                        if (! $wasGift) {
                            $this->logShopGift($order, $existing->product_id, $variantId, $quantity, $giftReason, 'Подарок от магазина');
                        }
                    }
                } elseif ($wasGift) {
                    // Подарок от магазина снят: позиция снова платная по каталожной цене, остаток возвращается.
                    $this->adjustShopGiftStock($existing->product_id, $existing->product_variant_id, -(int) $existing->quantity);
                    [$price, $discount, $catalogPriced] = $this->autoDiscountForNewItem($order, (int) $existing->product_id, $variantId, $price);
                    $this->logShopGift($order, $existing->product_id, $variantId, (int) $existing->quantity, '', 'Подарок от магазина снят, позиция платная');
                } else {
                    // В правке позиций карточка показывает цену до разовой ручной скидки и присылает её с пометкой.
                    $currentPrice = (float) $existing->price
                        + (! empty($item['price_before_manual_discount']) ? (float) $existing->manual_discount : 0.0);
                    if (abs($currentPrice - (float) $price) < 0.01) {
                        // Прежняя позиция: скидку не теряем, пока цена не менялась.
                        $price = (float) $existing->price;
                        $discount = (float) $existing->discount;
                        $manualShare = (float) $existing->manual_discount;
                    }
                    // Иначе цену задал менеджер: разовая скидка заказа ляжет на неё заново (afterItemsEdit).
                }

                $existing->update([
                    'color_id' => $item['color_id'] ?? null,
                    'legacy_sku' => $item['legacy_sku'] ?? null,
                    'legacy_name' => $item['legacy_name'] ?? null,
                    'quantity' => $quantity,
                    'price' => $price,
                    'discount' => $isGift ? 0 : $discount,
                    'manual_discount' => $isGift ? 0 : $manualShare,
                    'is_gift' => $isGift,
                    'promotion_id' => $promotionId,
                ]);

                if ($catalogPriced) {
                    $newCatalogItemIds[] = $existing->id;
                }

                continue;
            }

            if ($wantGift && ! empty($item['product_id'])) {
                // Новая подарочная позиция от магазина: 0 ₽, вне скидок и порога бесплатной доставки.
                // Причину и остаток проверяет shopGiftProblem до записи; здесь защита для прямых вызовов сервиса.
                if ($giftReason === '') {
                    throw new \InvalidArgumentException('Укажите причину подарка.');
                }
                $order->items()->create([
                    'product_id' => $item['product_id'],
                    'product_variant_id' => $variantId,
                    'color_id' => $item['color_id'] ?? null,
                    'quantity' => $quantity,
                    'price' => 0,
                    'discount' => 0,
                    'is_gift' => true,
                    'promotion_id' => null,
                ]);
                $this->adjustShopGiftStock((int) $item['product_id'], $variantId ? (int) $variantId : null, $quantity);
                $this->logShopGift($order, (int) $item['product_id'], $variantId, $quantity, $giftReason, 'Подарок от магазина');

                continue;
            }

            $catalogPriced = false;
            if (! empty($item['product_id'])) {
                // Новая позиция: админка присылает полную цену товара, автоскидку товара (как при
                // оформлении на сайте) применяем здесь, иначе заказ выходит дороже, чем показывает карточка.
                [$price, $discount, $catalogPriced] = $this->autoDiscountForNewItem($order, (int) $item['product_id'], $variantId, $price);
            }

            $created = $order->items()->create([
                'product_id' => $item['product_id'] ?? null,
                // В таблице order_items есть только product_variant_id.
                // Принимаем оба ключа от фронта на случай legacy-кода.
                'product_variant_id' => $variantId,
                'color_id' => $item['color_id'] ?? null,
                'legacy_sku' => $item['legacy_sku'] ?? null,
                'legacy_name' => $item['legacy_name'] ?? null,
                'quantity' => $quantity,
                'price' => $price,
                'discount' => $discount,
            ]);

            // Ручные скидки заказа и промокод ложатся только на новые позиции с каталожной ценой;
            // цену, которую менеджер задал сам, не трогаем.
            if ($catalogPriced) {
                $newCatalogItemIds[] = $created->id;
            }
        }

        // Строки, которых нет в новом списке, удаляются.
        foreach ($previous as $row) {
            if (! isset($consumed[$row->id])) {
                if ($row->is_gift && $row->promotion_id === null && $row->product_id) {
                    $this->adjustShopGiftStock($row->product_id, $row->product_variant_id, -(int) $row->quantity);
                    $this->logShopGift($order, $row->product_id, $row->product_variant_id, (int) $row->quantity, '', 'Подарок от магазина удалён');
                }
                $row->delete();
            }
        }

        app(OrderRecalculationService::class)->afterItemsEdit($order, $newCatalogItemIds);
    }

    /**
     * Прежняя строка заказа для позиции из запроса: по id строки (так различаются подарок и платная позиция
     * одного товара), а без id (старая админка) по товару и модификации.
     *
     * @param  \Illuminate\Support\Collection  $previous  строки заказа до правки
     * @param  array<int,bool>  $consumed  id строк, уже сопоставленных другими позициями запроса
     */
    private function matchPreviousItem($previous, array $item, $variantId, array $consumed): ?\App\Models\OrderItem
    {
        $productId = (int) ($item['product_id'] ?? 0);
        $variant = (int) ($variantId ?? 0);

        $sameItem = fn ($row) => ! isset($consumed[$row->id])
            && (int) ($row->product_id ?? 0) === $productId
            && (int) ($row->product_variant_id ?? 0) === $variant
            // Импортированные позиции без товара различаются артикулом и названием.
            && ($productId !== 0
                || ((string) $row->legacy_sku === (string) ($item['legacy_sku'] ?? '')
                    && (string) $row->legacy_name === (string) ($item['legacy_name'] ?? '')));

        if (! empty($item['id'])) {
            $row = $previous->firstWhere('id', (int) $item['id']);

            // Строку с другим товаром считаем новой позицией (замена товара), а не правкой прежней.
            return $row && $sameItem($row) ? $row : null;
        }

        $row = $previous->first(fn ($candidate) => ! $candidate->is_gift && $sameItem($candidate));
        if (! $row && (float) ($item['price'] ?? 0) < 0.01) {
            $row = $previous->first(fn ($candidate) => $candidate->is_gift && $sameItem($candidate));
        }

        return $row;
    }

    /**
     * Что мешает сохранить подарки от магазина в этом списке позиций: нет причины или не хватает остатка.
     * Подарок от магазина — строка с is_gift и без акции. Проверяется до записи, чтобы менеджер получил
     * понятный отказ (422), а не общую ошибку сохранения. Отдельно: один и тот же товар и вариант нельзя держать
     * в заказе платной позицией и подарком (склейка в МойСклад даст среднюю цену вместо 0 ₽).
     */
    public function shopGiftProblem(Order $order, array $items): ?string
    {
        $previous = $order->items()->get();
        $consumed = [];
        $need = [];
        // Один товар (вариант) платной позицией и подарком одновременно: МойСклад склеит их в одну строку
        // со средней ценой, и в чеке не будет 0 ₽. Ключ как у склейки: товар и модификация.
        $paid = [];
        $gifts = [];

        foreach ($items as $item) {
            if (! is_array($item) || empty($item['product_id']) || (int) ($item['quantity'] ?? 0) < 1) {
                continue;
            }
            $variantId = $item['product_variant_id'] ?? $item['variant_id'] ?? null;
            $existing = $this->matchPreviousItem($previous, $item, $variantId, $consumed);
            if ($existing) {
                $consumed[$existing->id] = true;
                if ($existing->is_gift && $existing->promotion_id !== null) {
                    continue;
                }
            }

            $wasGift = $existing && $existing->is_gift;
            $wantGift = array_key_exists('is_gift', $item) ? (bool) $item['is_gift'] : $wasGift;

            $pairKey = (int) $item['product_id'].'|'.(int) $variantId;
            // «Новая» строка: появилась или сменила вид (платная стала подаркам и наоборот). Старые пары из
            // прежних заказов не мешают сохранению, пока их не трогают.
            $isNew = ! $existing || (bool) $wasGift !== (bool) $wantGift;
            $bucket = $wantGift ? 'gifts' : 'paid';
            ${$bucket}[$pairKey] = (${$bucket}[$pairKey] ?? false) || $isNew;

            if (! $wantGift) {
                continue;
            }

            $quantity = (int) $item['quantity'];
            if (! $wasGift && trim((string) ($item['gift_reason'] ?? '')) === '') {
                return 'Укажите причину подарка: она попадёт в историю заказа.';
            }

            $extra = $wasGift ? max(0, $quantity - (int) $existing->quantity) : $quantity;
            if ($extra > 0) {
                $key = (int) $item['product_id'].'|'.(int) $variantId;
                $need[$key] = ($need[$key] ?? ['product' => (int) $item['product_id'], 'variant' => $variantId ? (int) $variantId : null, 'qty' => 0]);
                $need[$key]['qty'] += $extra;
            }
        }

        foreach ($gifts as $pairKey => $giftIsNew) {
            if (isset($paid[$pairKey]) && ($giftIsNew || $paid[$pairKey])) {
                [$productId, $variantId] = array_map('intval', explode('|', $pairKey));

                return 'Товар «'.$this->itemTitle($productId, $variantId ?: null).'» нельзя держать в заказе одновременно платной позицией '
                    .'и подарком: МойСклад склеит строки, и в чеке не будет 0 ₽. Выберите для подарка другой товар, размер или цвет.';
            }
        }

        foreach ($need as $row) {
            $model = $row['variant'] ? \App\Models\ProductVariant::find($row['variant']) : \App\Models\Product::find($row['product']);
            $stock = $model?->stock_quantity;
            if ($model && $stock !== null && $stock !== '' && (float) $stock < $row['qty']) {
                return 'Подарка «'.$this->itemTitle($row['product'], $row['variant']).'» нет в наличии: на сайте '
                    .rtrim(rtrim(number_format((float) $stock, 2, '.', ''), '0'), '.').', нужно '.$row['qty'].'.';
            }
        }

        return null;
    }

    /** Списать остаток подарка (положительное число) или вернуть его (отрицательное): так же, как у подарка акции. */
    private function adjustShopGiftStock(?int $productId, ?int $variantId, int $writeOff): void
    {
        if ($writeOff === 0 || ! $productId) {
            return;
        }

        $query = $variantId
            ? \App\Models\ProductVariant::query()->whereKey($variantId)
            : \App\Models\Product::query()->whereKey($productId);
        // Пустой остаток означает «не ведётся»: его не трогаем.
        $query = $query->whereNotNull('stock_quantity');

        $writeOff > 0 ? $query->decrement('stock_quantity', $writeOff) : $query->increment('stock_quantity', -$writeOff);
    }

    private function logShopGift(Order $order, ?int $productId, $variantId, int $quantity, string $reason, string $what): void
    {
        $text = $what.': '.$this->itemTitle($productId, $variantId ? (int) $variantId : null).' (x'.$quantity.')';
        if ($reason !== '') {
            $text .= '. Причина: '.$reason;
        }
        $this->historyService->logNote($order, $text);
    }

    private function itemTitle(?int $productId, ?int $variantId): string
    {
        $name = $productId ? (string) \App\Models\Product::query()->whereKey($productId)->value('name') : '';
        $variant = $variantId ? (string) \App\Models\ProductVariant::query()->whereKey($variantId)->value('name') : '';

        $title = $name !== '' ? $name : 'товар #'.$productId;

        return $variant !== '' ? $title.' ('.$variant.')' : $title;
    }

    /**
     * Цена и скидка новой позиции заказа с учётом автоскидки товара.
     *
     * Менеджерская цена не трогается: пересчёт идёт, только если админка прислала полную цену товара
     * (тогда ставим цену со скидкой) либо уже цену со скидкой (тогда только фиксируем размер скидки).
     *
     * @return array{0: float|int|string, 1: float, 2: bool} [цена позиции, скидка на единицу, цена взята из каталога]
     */
    private function autoDiscountForNewItem(Order $order, int $productId, $variantId, $submittedPrice): array
    {
        try {
            $model = $variantId
                ? \App\Models\ProductVariant::find($variantId)
                : \App\Models\Product::find($productId);
            if (! $model) {
                return [$submittedPrice, 0.0, false];
            }

            $base = (float) $model->price;
            $customerType = $order->client_id
                ? \App\Models\Discount::CUSTOMER_TYPE_AUTHORIZED
                : \App\Models\Discount::CUSTOMER_TYPE_GUEST;
            // Мутирует модель: price становится ценой после автоскидки, total_discount — размером скидки.
            $this->orderValidationService->applyDiscountToProduct($model, $customerType);

            $perUnit = (float) ($model->total_discount ?? 0);
            $submitted = (float) $submittedPrice;
            if ($perUnit < 0.01) {
                return [$submittedPrice, 0.0, abs($submitted - $base) < 0.01];
            }

            if (abs($submitted - $base) < 0.01) {
                return [round((float) $model->price, 2), round($perUnit, 2), true];
            }
            if (abs($submitted - (float) $model->price) < 0.01) {
                return [$submittedPrice, round($perUnit, 2), true];
            }
        } catch (\Throwable $exception) {
            Log::warning('OrderUpdate: auto discount for a new item failed, price kept as submitted', [
                'order_id' => $order->id,
                'product_id' => $productId,
                'error' => $exception->getMessage(),
            ]);
        }

        return [$submittedPrice, 0.0, false];
    }

    /**
     * Отпечаток всего, что уходит в документ «Заказ покупателя» МойСклад, кроме треков.
     *
     * Админка при любом сохранении присылает заказ целиком, поэтому по составу запроса не понять,
     * менялось ли что-то: сравниваем значения в базе до и после.
     */
    private function moyskladFingerprint(Order $order): string
    {
        $order = Order::query()->with(['items', 'address', 'client.profile'])->findOrFail($order->id);

        $text = fn ($value) => trim((string) match (true) {
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i'),
            default => $value,
        });
        $pick = fn ($model, array $keys) => array_map(fn (string $key) => $text($model?->getAttribute($key)), $keys);

        $items = $order->items
            ->map(fn ($item) => [(int) $item->product_id, (int) $item->product_variant_id, (int) $item->quantity, round((float) $item->price, 2)])
            ->sortBy(fn (array $row) => implode('-', $row))
            ->values()
            ->all();

        return md5(json_encode([
            'order' => $pick($order, [
                'status', 'payment_status', 'payment_method', 'delivery_method_id', 'delivery_cost', 'delivery_date',
                'delivery_comment', 'notes', 'no_receipt', 'export_country', 'client_id', 'email',
            ]),
            'items' => $items,
            'address' => $pick($order->address, [
                'country', 'region', 'city', 'address', 'postal_code', 'house', 'apartment',
                'recipient_first_name', 'recipient_last_name', 'recipient_middle_name', 'recipient_phone',
            ]),
            // Из них МойСклад берёт контрагента.
            'client' => $pick($order->client, ['email', 'phone']),
            'profile' => $pick($order->client?->profile, ['first_name', 'last_name', 'middle_name', 'phone']),
        ], JSON_UNESCAPED_UNICODE));
    }

    /** Треки из «Полей заказа», которые есть в МойСклад. Общий «Трек-номер» отслеживает OrderObserver. */
    private function moyskladTracks(Order $order): array
    {
        $meta = is_array($order->legacy_meta) ? $order->legacy_meta : [];

        return array_map(
            fn (string $key) => (string) ($meta[$key] ?? ''),
            ['cdek_track_number', 'russian_post_tracking_number', 'russian_post_track'],
        );
    }

    /**
     * Отпечаток всего, что влияет на правила бесплатной доставки: позиции с ценами,
     * промокод, способ доставки и оплаты, данные доставки, адрес, подарочная карта.
     */
    private function freeShippingFingerprint(Order $order): string
    {
        $items = $order->items()->get()
            ->map(fn ($item) => [
                (int) $item->product_id,
                (int) $item->product_variant_id,
                (int) $item->quantity,
                round((float) $item->price, 2),
                (bool) $item->is_gift,
            ])
            ->sortBy(fn ($row) => $row[0].'-'.$row[1].'-'.$row[4])
            ->values()
            ->all();
        $address = $order->address()->first();
        $payment = $order->payment_method;

        return md5(json_encode([
            'items' => $items,
            'promo' => $order->promo_code_id,
            'delivery_method' => $order->delivery_method_id,
            'delivery_cost_manual' => (bool) $order->delivery_cost_manual,
            'payment' => $payment instanceof \BackedEnum ? $payment->value : (string) $payment,
            'delivery_data' => $order->delivery_data,
            'gift_card' => round((float) $order->gift_card_amount, 2),
            'geo' => [$address?->country, $address?->region, $address?->city],
        ], JSON_UNESCAPED_UNICODE));
    }

    /**
     * Переприменить правила бесплатной доставки после изменения заказа.
     *
     * Дёргается только когда менялось что-то, влияющее на условия правил, —
     * чтобы правка комментария или статуса не трогала стоимость доставки.
     *
     * Если менеджер сам изменил `delivery_cost`, его значение становится новой
     * тарифной базой: при сработавшем правиле доставка будет 0, но в
     * `delivery_cost_original` ляжет именно введённая сумма, и она вернётся,
     * когда правило перестанет подходить.
     */
    private function recalculateFreeShipping(Order $order, array $data, ?string $fingerprintBefore = null): void
    {
        // Админка присылает способ доставки и оплаты при ЛЮБОМ сохранении (даже смене статуса),
        // поэтому «ключ есть в запросе» ничего не значит. Пересчитываем, только если реально
        // изменилось то, от чего зависят правила (состав и цены, промокод, доставка, оплата,
        // адрес, подарочная карта), либо менеджер сам задал стоимость доставки. Иначе заказ,
        // получивший бесплатную доставку по акции, терял её при смене статуса (218 заказов,
        // 9 ноября: после окончания акции склад переводил заказы «В работу», и доставка
        // возвращалась из delivery_cost_original).
        $costEdited = array_key_exists('delivery_cost', $data);
        if (! $costEdited && $fingerprintBefore !== null
            && $this->freeShippingFingerprint($order) === $fingerprintBefore) {
            return;
        }

        $baseOverride = array_key_exists('delivery_cost', $data) && is_numeric($data['delivery_cost'])
            ? (float) $data['delivery_cost']
            : null;

        try {
            $this->freeShippingService->applyToOrder(
                $order->refresh()->load(['items', 'address', 'deliveryMethod']),
                [],
                $baseOverride
            );
        } catch (\Throwable $e) {
            // Пересчёт доставки не должен ломать сохранение заказа.
            Log::error('Failed to recalculate free shipping on order update', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Переприменить промокод к заказу заново (например, после снятия ручной скидки).
     * Чисто снимает текущий промокод (удаляет usage, декрементит times_used)
     * и применяет тот же код заново к актуальным ценам позиций.
     */
    public function reapplyPromoCode(Order $order): void
    {
        $promoCode = $order->promo_code_id
            ? PromoCode::find($order->promo_code_id)
            : null;

        if (!$promoCode) {
            return;
        }

        $code = $promoCode->code;

        // Самостоятельно снимаем старое использование, чтобы applyPromoCodeChange
        // не создал дубль usage и не инкрементировал times_used повторно.
        $promoCode->usages()->where('order_id', $order->id)->delete();
        $this->decrementPromoUsage($promoCode);

        // Сбрасываем привязку и в памяти, и в БД, чтобы applyPromoCodeChange
        // не пошёл по ветке «без изменений» и не пытался ещё раз снять промо.
        $order->promo_code_id = null;
        $order->save();

        $this->applyPromoCodeChange($order, $code);
    }

    /**
     * Применить/снять промокод к существующему заказу.
     * Вызывается из update() когда в payload пришёл ключ `promo_code`.
     *
     * Логика:
     * - Если код пустой и был привязан — снимаем (decrement times_used + удаляем usage).
     * - Если код задан и совпадает с текущим — ничего не делаем.
     * - Иначе валидируем новый код и привязываем (заменяя предыдущий, если был).
     */
    private function applyPromoCodeChange(Order $order, ?string $newCode): void
    {
        $currentPromoId = $order->promo_code_id;
        $currentCode = $currentPromoId
            ? optional(PromoCode::find($currentPromoId))->code
            : null;

        $newCode = $newCode !== null ? trim($newCode) : null;
        if ($newCode === '') {
            $newCode = null;
        }

        // Без изменений
        if ($newCode === $currentCode) {
            return;
        }

        // Снятие старого промокода (если был): удаляем usage, decrement times_used.
        // Цены и pivot ручных скидок ниже пересчитает OrderDiscountService::recalculate().
        if ($currentPromoId) {
            $oldPromo = PromoCode::find($currentPromoId);
            if ($oldPromo) {
                $oldPromo->usages()
                    ->where('order_id', $order->id)
                    ->delete();
                $this->decrementPromoUsage($oldPromo);
            }
            $order->promo_code_id = null;
        }

        // Если новый код пустой — просто очистка промокода и пересчёт.
        if ($newCode === null) {
            $order->save();
            $this->resolveDiscountService()->recalculate($order->fresh());
            return;
        }

        // Валидация нового промокода
        $client = $order->client;
        if (! $client) {
            Log::warning('OrderUpdate: client missing, cannot validate promo code', [
                'order_id' => $order->id,
            ]);
            // Сохраним состояние с уже отвязанным старым промо.
            $order->save();
            $this->resolveDiscountService()->recalculate($order->fresh());
            return;
        }

        // Менеджер может применять и скрытые промокоды.
        $validation = $this->promoValidationService->validate($newCode, $client, true);
        if (! $validation['success']) {
            // Не падаем — просто не применяем новый. Старый уже отвязан.
            // Контроллер для валидации нового кода должен использовать /api/promo-codes/validate.
            Log::info('OrderUpdate: promo code validation failed', [
                'order_id' => $order->id,
                'code' => $newCode,
                'reason' => $validation['code'] ?? 'unknown',
            ]);
            $order->save();
            $this->resolveDiscountService()->recalculate($order->fresh());
            return;
        }

        $promoCode = $validation['promo_code'];

        // Минимальная сумма заказа промокода («Красный конверт»: сертификат от 3 000 ₽). Позиции ещё несут цену
        // со старым промокодом (если он был), поэтому его скидку возвращаем в сумму. Не набирается — не применяем.
        $minimum = $this->promoValidationService->checkMinimumOrderAmount($promoCode, $this->orderItemsAmountBeforePromo($order));
        if (! $minimum['success']) {
            Log::info('OrderUpdate: promo code minimum order amount not met', [
                'order_id' => $order->id,
                'code' => $newCode,
                'required' => $minimum['required_amount'],
                'current' => $minimum['current_amount'],
            ]);
            $order->save();
            $this->resolveDiscountService()->recalculate($order->fresh());
            try {
                $this->historyService->logNote($order, 'Промокод '.$newCode.' не применён. '.$minimum['message']);
            } catch (\Throwable $exception) {
                Log::warning('OrderUpdate: could not log the promo code note', ['order_id' => $order->id, 'error' => $exception->getMessage()]);
            }

            return;
        }

        // Привязываем промокод и фиксируем usage / times_used.
        // Сами цены позиций, total_items_discount, total_promo_discount, pivot
        // ручных скидок пересчитает OrderDiscountService::recalculate() ниже —
        // он уважает discount_behavior (replace/stack/skip) и стекает ручные
        // скидки поверх auto, что эта функция исторически делала неполно.
        $order->promo_code_id = $promoCode->id;
        $order->save();

        $promoCode->usages()->create([
            'client_id'       => $client->id,
            'order_id'        => $order->id,
            'discount_amount' => 0, // обновим после recalc, когда узнаем точную сумму
        ]);
        $promoCode->increment('times_used');

        $fresh = $order->fresh();
        $this->resolveDiscountService()->recalculate($fresh);
        $fresh->refresh();

        // Сохраняем total_amount_original = сумма оригиналов (до скидок).
        $totalDiscountAmount = (float) ($fresh->total_items_discount ?? 0)
            + (float) ($fresh->total_promo_discount ?? 0);
        $totalOriginal = $fresh->items()
            ->where('is_gift', false)
            ->sum(\Illuminate\Support\Facades\DB::raw('quantity * price'))
            + $totalDiscountAmount;
        $fresh->total_amount_original = round((float) $totalOriginal, 2);
        $fresh->save();

        // Обновляем discount_amount в записи usage актуальной суммой.
        $promoCode->usages()
            ->where('order_id', $order->id)
            ->update(['discount_amount' => round((float) $fresh->total_promo_discount, 2)]);
    }

    /**
     * Товары заказа до промокода: цена × количество без подарочных позиций и позиций «Подарочный сертификат»
     * плюс скидка действующего промокода (цены позиций уже её содержат).
     */
    private function orderItemsAmountBeforePromo(Order $order): float
    {
        $order->loadMissing('items.product');

        $total = 0.0;
        foreach ($order->items as $item) {
            if ($item->is_gift || $item->product?->name === PromoCode::GIFT_CARD_PRODUCT_NAME) {
                continue;
            }
            $total += (float) $item->price * (int) $item->quantity;
        }

        return round($total + (float) ($order->total_promo_discount ?? 0), 2);
    }

    /**
     * Лениво резолвим OrderDiscountService, чтобы не плодить циклическую
     * зависимость в конструкторе (OrderDiscountService -> OrderUpdateService).
     */
    private function resolveDiscountService(): \App\Services\Order\OrderDiscountService
    {
        return app(\App\Services\Order\OrderDiscountService::class);
    }

    private function decrementPromoUsage(PromoCode $promoCode): void
    {
        DB::table('promo_codes')
            ->where('id', $promoCode->id)
            ->update(['times_used' => DB::raw('GREATEST(times_used - 1, 0)')]);
    }

    /**
     * Переприменить «авто-скидки» (от привязки Product↔Discount) к позициям заказа.
     *
     * Используется при снятии ручной скидки или промокода: после того как мы
     * восстановили item.price до состояния без скидок, нам нужно вернуть на
     * место авто-скидку, иначе пропадает зачёркнутая цена и блок «Скидка»
     * исчезает целиком (даже если у товара действительно есть скидка
     * через Discount-привязку).
     *
     * Логика: для каждой не-подарочной позиции грузим product / variant,
     * прогоняем через applyDiscountToProduct (тот же путь, что в каталоге
     * и валидации заказа), записываем item.price = price_after_discount,
     * item.discount = total_discount per unit.
     *
     * После выполнения order.total_items_discount пересчитан по items.
     * Поле total_promo_discount этот метод не трогает.
     */
    public function reapplyAutoDiscounts(Order $order): void
    {
        $totalItemsDiscount = 0.0;

        foreach ($order->items()->get() as $item) {
            if ($item->is_gift || ! $item->product_id) {
                continue;
            }

            $model = $item->product_variant_id
                ? \App\Models\ProductVariant::find($item->product_variant_id)
                : \App\Models\Product::find($item->product_id);

            if (! $model) {
                continue;
            }

            // applyDiscountToProduct мутирует модель: model->price становится
            // ценой после авто-скидки, model->total_discount — размер скидки.
            $customerType = $order->client_id
                ? \App\Models\Discount::CUSTOMER_TYPE_AUTHORIZED
                : \App\Models\Discount::CUSTOMER_TYPE_GUEST;
            $this->orderValidationService->applyDiscountToProduct($model, $customerType);

            // Ступенчатая акция заказа: процент зафиксирован в позиции при оформлении.
            $tierDiscount = app(\App\Services\Promotion\TieredDiscountService::class)
                ->snapshotUnitDiscount($order, $item, (float) $model->price);

            $perUnitDiscount = (float) ($model->total_discount ?? 0) + $tierDiscount;
            $newPrice = (float) $model->price - $tierDiscount;

            $item->update([
                'price'    => round($newPrice, 2),
                'discount' => round($perUnitDiscount, 2),
            ]);

            $totalItemsDiscount += $perUnitDiscount * (int) $item->quantity;
        }

        $order->total_items_discount = round($totalItemsDiscount, 2);
        $order->discount_amount = round(
            (float) $order->total_items_discount + (float) ($order->total_promo_discount ?? 0),
            2
        );
        $order->save();
    }

    /**
     * Проверить можно ли редактировать заказ
     */
    /** Поля, которые можно менять даже у доставленного заказа. */
    public const COMMENT_FIELDS = ['seller_comment', 'notes'];

    /**
     * Статусы, с которых состав и сумма заказа не меняются (решение Q4): с «Отгружен» и дальше.
     * Правка в «Новый», «Согласован», «В работе»; комментарии, менеджер и адрес правятся всегда.
     */
    public const COMPOSITION_LOCKED_STATUSES = [
        OrderStatus::SHIPPED,
        OrderStatus::DELIVERED,
        OrderStatus::CANCELLED,
        OrderStatus::PRODUCT_RETURN,
        OrderStatus::RETURN_PAYMENT,
    ];

    public const COMPOSITION_LOCKED_MESSAGE = 'Состав и сумма заказа не меняются со статуса «Отгружен». Верните заказ в работу или оформите новый.';

    public const GIFT_CARD_SPENT_MESSAGE = 'Заказ нельзя вернуть в работу: на подарочном сертификате уже нет нужной суммы. Оформите новый заказ.';

    /** Закрыт ли состав заказа для правок по его статусу (для явных действий: добавить позицию, скидка). */
    public function isCompositionLocked(Order $order): bool
    {
        return in_array($order->status, self::COMPOSITION_LOCKED_STATUSES, true);
    }

    /**
     * Сообщение об отказе, если запрос реально меняет состав или сумму заказа, закрытого для правок.
     *
     * Админка шлёт при любом сохранении и позиции, и промокод, и способ доставки, поэтому сравниваем
     * значения с базой, а не смотрим на наличие ключей: смена статуса «Отгружен» → «Доставлен» не должна
     * упираться в запрет. Вызывать до записи.
     */
    public function compositionLockedReason(Order $order, array $data): ?string
    {
        if ($order->status === OrderStatus::CANCELLED
            && ($data['status'] ?? null) === OrderStatus::NEW->value
            && ! app(\App\Services\GiftCard\GiftCardService::class)->canHoldForOrder($order)) {
            return self::GIFT_CARD_SPENT_MESSAGE;
        }

        if (! $this->isCompositionLocked($order) || ! $this->changesComposition($order, $data)) {
            return null;
        }

        return self::COMPOSITION_LOCKED_MESSAGE;
    }

    private function changesComposition(Order $order, array $data): bool
    {
        if (isset($data['items']) && is_array($data['items']) && $this->itemsDiffer($order, $data['items'])) {
            return true;
        }

        if (array_key_exists('promo_code', $data)) {
            $incoming = trim((string) ($data['promo_code'] ?? ''));
            $current = $order->promo_code_id ? (string) PromoCode::withTrashed()->whereKey($order->promo_code_id)->value('code') : '';
            if ($incoming !== $current) {
                return true;
            }
        }

        if (array_key_exists('delivery_cost', $data)
            && abs(round((float) ($data['delivery_cost'] ?? 0), 2) - round((float) ($order->delivery_cost ?? 0), 2)) >= 0.005) {
            return true;
        }

        // Снятие или установка «платной доставки» тоже может поменять итог.
        if (array_key_exists('delivery_cost_manual', $data)
            && (bool) $data['delivery_cost_manual'] !== (bool) $order->delivery_cost_manual) {
            return true;
        }

        // Смена способа доставки обнуляет стоимость доставки, то есть меняет итог.
        return ! empty($data['delivery_method_id'])
            && (int) $data['delivery_method_id'] !== (int) $order->delivery_method_id;
    }

    /** Отличается ли присланный список позиций от позиций заказа (товар, модификация, количество, цена). */
    private function itemsDiffer(Order $order, array $items): bool
    {
        $signature = fn (array $row) => implode('|', [
            (string) (($row['product_id'] ?? null) ?: ($row['legacy_sku'] ?? null) ?: ($row['legacy_name'] ?? '')),
            (int) ($row['product_variant_id'] ?? $row['variant_id'] ?? 0),
            (int) ($row['quantity'] ?? 0),
            number_format((float) ($row['price'] ?? 0), 2, '.', ''),
        ]);

        $incoming = collect($items)
            ->filter(fn ($row) => is_array($row)
                && (! empty($row['product_id']) || ! empty($row['legacy_sku']) || ! empty($row['legacy_name']))
                && (int) ($row['quantity'] ?? 0) > 0)
            ->map($signature)
            ->sort()
            ->values()
            ->all();

        // Как и updateOrderItems: пустой или невалидный список позиции не трогает.
        if ($incoming === []) {
            return false;
        }

        // Пометка «подарок» у прежней строки изменилась: это тоже правка состава.
        $currentRows = $order->items()->get();
        foreach ($items as $row) {
            if (is_array($row) && ! empty($row['id']) && array_key_exists('is_gift', $row)) {
                $existing = $currentRows->firstWhere('id', (int) $row['id']);
                if ($existing && (bool) $row['is_gift'] !== (bool) $existing->is_gift) {
                    return true;
                }
            }
        }

        $current = $currentRows
            ->map(fn ($item) => $signature([
                'product_id' => $item->product_id,
                'legacy_sku' => $item->legacy_sku,
                'legacy_name' => $item->legacy_name,
                'product_variant_id' => $item->product_variant_id,
                'quantity' => $item->quantity,
                'price' => $item->price,
            ]))
            ->sort()
            ->values()
            ->all();

        return $incoming !== $current;
    }

    public function canUpdate(Order $order, array $data = []): bool
    {
        if ($order->status === OrderStatus::DELIVERED) {
            return $data !== [] && array_diff(array_keys($data), self::COMMENT_FIELDS) === [];
        }

        // Отменённый заказ можно только вернуть в статус «Новый».
        if ($order->status === OrderStatus::CANCELLED) {
            return count($data) === 1 && ($data['status'] ?? null) === OrderStatus::NEW->value;
        }

        return ! in_array($order->status, [
            OrderStatus::CANCELLED,
            OrderStatus::DELIVERED,
        ]);
    }
}
