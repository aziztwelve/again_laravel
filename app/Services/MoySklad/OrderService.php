<?php

namespace App\Services\MoySklad;

use App\Models\Order;
use App\Models\OrderItem;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Сервис выгрузки заказов покупателей в МойСклад.
 *
 * Создаёт документ «Заказ покупателя» (customerorder) через JSON API 1.2.
 * Вызывать метод pushOrder() вручную или из события/хука после оформления заказа.
 *
 * ИСПОЛЬЗОВАНИЕ:
 *   $service = new \App\Services\MoySklad\OrderService();
 *   $msOrderId = $service->pushOrder($order);
 */
class OrderService
{
    use GuardsDocumentCreation;
    use MergesPositions;

    private string $baseURL = 'https://api.moysklad.ru/api/remap/1.2';
    private string $token;

    public function __construct()
    {
        $settings = \App\Models\DeliveryServiceSetting
            ::where('service_name', 'moysklad')
            ->first();

        if (! $settings) {
            throw new Exception('Настройки для МойСклад не найдены. Пожалуйста, настройте сервис в админке.');
        }

        $this->token = $settings->token;
    }

    // -------------------------------------------------------------------------
    // Публичный API
    // -------------------------------------------------------------------------

    /**
     * Выгрузить заказ в МойСклад: создаёт документ «Заказ покупателя» при
     * первой синхронизации либо обновляет существующий (если у заказа уже
     * сохранён moysklad_order_uuid). Сохраняет результат в
     * order.moysklad_order_uuid / order.moysklad_synced_at.
     *
     * @param  Order  $order  Заказ с подгруженными items и address
     * @return string UUID заказа в МойСклад
     *
     * @throws Exception
     */
    /** Услуга «Доставка» в аккаунте МойСклад (её используют заказы, оформленные раньше). */
    public const DELIVERY_SERVICE_UUID = 'e0d2dde5-b704-11f0-0a80-0c220015352d';

    /**
     * Строка заказа с услугой «Доставка»: цена — стоимость доставки заказа, количество 1.
     */
    public static function deliveryPosition(float $cost, string $baseURL, string $serviceUuid): array
    {
        return [
            'assortment' => [
                'meta' => [
                    'href'      => "{$baseURL}/entity/service/{$serviceUuid}",
                    'type'      => 'service',
                    'mediaType' => 'application/json',
                ],
            ],
            'price'    => (int) round(max(0, $cost) * 100),
            'quantity' => 1,
            'vat'        => self::defaultVat(),
            'vatEnabled' => true,
        ];
    }

    /** Ставка НДС по умолчанию (%): доставка и товары без ставки в МойСклад. */
    public static function defaultVat(): int
    {
        return (int) config('payment.receipt_default_vat', 5);
    }

    /**
     * Обновить в МойСклад ТОЛЬКО поле «Трек номер» уже выгруженного заказа.
     * В отличие от pushOrder() не трогает статус, позиции, адрес и остальные поля, поэтому
     * подходит для массовых правок трека (pushOrder приводит статус МойСклад к статусу сайта).
     */
    public function pushTrackingNumber(Order $order, string $value): bool
    {
        if (empty($order->moysklad_order_uuid)) {
            return false;
        }

        $meta = $this->resolveCustomAttributeMetas()['Трек номер'] ?? null;
        if (! $meta) {
            throw new Exception('МойСклад: в заказе покупателя нет поля «Трек номер»');
        }

        return $this->putAttributes($order, [['meta' => $meta, 'value' => $value]]);
    }

    /**
     * Отправить в МойСклад только треки заказа («Трек номер» и «Трек номер ПР»), как pushTrackingNumber():
     * статус, позиции и адрес документа не меняются.
     */
    public function pushTracks(Order $order): bool
    {
        if (empty($order->moysklad_order_uuid)) {
            return false;
        }

        $order->loadMissing(['deliveryMethod', 'cdekOrder', 'yandexOrder']);
        $metas = $this->resolveCustomAttributeMetas();
        $attributes = [];
        foreach (['Трек номер' => $this->trackingNumber($order), 'Трек номер ПР' => $this->postTrackingNumber($order)] as $name => $value) {
            if (filled($value) && isset($metas[$name])) {
                $attributes[] = ['meta' => $metas[$name], 'value' => $value];
            }
        }

        return $attributes !== [] && $this->putAttributes($order, $attributes);
    }

    private function putAttributes(Order $order, array $attributes): bool
    {

        $response = Http::withHeaders([
            'Authorization'   => 'Bearer ' . $this->token,
            'Accept-Encoding' => 'gzip',
            'Content-Type'    => 'application/json',
        ])->put("{$this->baseURL}/entity/customerorder/{$order->moysklad_order_uuid}", [
            'attributes' => $attributes,
        ]);

        if (! $response->successful()) {
            throw new Exception('МойСклад: не удалось обновить трек. ' . ($response->json('errors.0.error') ?? $response->body()));
        }

        return true;
    }

    public function pushOrder(Order $order): string
    {
        $order->loadMissing(['items.variant', 'items.product', 'address', 'client', 'deliveryMethod']);

        $organizationMeta = $this->getOrganizationMeta();
        $agentMeta        = $this->resolveAgentMeta($order);
        $positions        = $this->buildPositions($order);

        $this->logIncompletePositionsIfAny($order, $positions);

        // Доставка — отдельная строка-услуга, всегда (даже за 0 ₽), как в заказах
        // МойСклад, оформленных раньше.
        $positions[] = self::deliveryPosition(
            (float) $order->delivery_cost,
            $this->baseURL,
            (string) config('services.moysklad.delivery_service_uuid', self::DELIVERY_SERVICE_UUID),
        );

        $payload = [
            'organization' => ['meta' => $organizationMeta],
            'agent'        => ['meta' => $agentMeta],
            'name'         => (string) $order->order_number,
            'externalCode' => (string) $order->id,
            'moment'       => $order->created_at->format('Y-m-d H:i:s'),
            'description'  => $this->buildDescription($order),
            'positions'    => $positions,
            // МойСклад не берёт НДС из карточки при создании заказа через API:
            // без явной ставки позиции получают «без НДС».
            'vatEnabled'   => true,
            'vatIncluded'  => true,
        ];

        // Склад заказа: без него поле «Склад» в заказе пустое, хотя резерв
        // привязан к складу.
        if ($storeMeta = $this->getStoreMeta()) {
            $payload['store'] = ['meta' => $storeMeta];
        }

        // Адрес доставки (строкой — самый простой вариант)
        $shipmentAddress = $this->buildShipmentAddress($order);
        if ($shipmentAddress) {
            $payload['shipmentAddress'] = $shipmentAddress;
        }

        // Статус документа в МойСклад — сопоставляем по названию статуса
        // заказа на сайте (OrderStatus::label()) с настроенными статусами
        // документа «Заказ покупателя» в конкретном аккаунте МойСклад.
        // Если совпадения нет (аккаунт не настроен под наши статусы) —
        // просто не передаём state, МойСклад оставит текущий/дефолтный.
        $stateMeta = $this->resolveStateMeta($order->status, $order->isPaid());
        if ($stateMeta) {
            $payload['state'] = ['meta' => $stateMeta];
        }

        // Дополнительные поля заказа покупателя в МойСклад. Чек передаём
        // только при значении «Не пробивать»; пустую страну экспорта не
        // отправляем, чтобы не затирать значение без явного выбора.
        $attributes = $this->buildCustomAttributes($order);
        if ($attributes !== []) {
            $payload['attributes'] = $attributes;
        }

        // Планируемая дата доставки
        if ($order->delivery_date) {
            $payload['deliveryPlannedMoment'] = $order->delivery_date->format('Y-m-d H:i:s');
        }

        // Первая выгрузка: документ мог создаться, а ответ — не дойти (заказ 41832
        // попал в МойСклад дважды). Если он уже там, обновляем его, а не создаём второй.
        $pendingKey = "moysklad:order-create-pending:{$order->id}";

        if (empty($order->moysklad_order_uuid) && ($existingId = $this->findExistingOrderId($order))) {
            $order->forceFill(['moysklad_order_uuid' => $existingId])->save();
            Cache::forget($pendingKey);
            Log::warning('MoySklad: заказ уже есть в МойСклад, связываем и обновляем', [
                'order_id'    => $order->id,
                'ms_order_id' => $existingId,
            ]);
        }

        $isUpdate = ! empty($order->moysklad_order_uuid);

        $request = Http::withHeaders([
            'Authorization'   => 'Bearer ' . $this->token,
            'Accept-Encoding' => 'gzip',
            'Content-Type'    => 'application/json',
        ])->timeout(self::WRITE_TIMEOUT_SECONDS);

        if (! $isUpdate) {
            $this->claimCreation($pendingKey);
        }

        $response = $isUpdate
            ? $request->put("{$this->baseURL}/entity/customerorder/{$order->moysklad_order_uuid}", $payload)
            : $request->post("{$this->baseURL}/entity/customerorder", $payload);

        if (! $isUpdate) {
            $this->settleCreation($pendingKey, $response);
        }

        if (! $response->successful()) {
            Log::error('MoySklad: ошибка ' . ($isUpdate ? 'обновления' : 'создания') . ' заказа', [
                'order_id' => $order->id,
                'status'   => $response->status(),
                'body'     => $response->body(),
                'payload'  => $payload,
            ]);

            throw new Exception(
                'МойСклад: не удалось ' . ($isUpdate ? 'обновить' : 'создать') . ' заказ. '
                . ($response->json('errors.0.error') ?? $response->body())
            );
        }

        $msOrderId = $response->json('id');

        $order->forceFill([
            'moysklad_order_uuid' => $msOrderId,
            'moysklad_synced_at' => now(),
        ])->save();

        Log::info('MoySklad: заказ успешно ' . ($isUpdate ? 'обновлён' : 'создан'), [
            'order_id'    => $order->id,
            'ms_order_id' => $msOrderId,
        ]);

        return $msOrderId;
    }

    /**
     * Найти в МойСклад уже созданный документ этого заказа: тот же номер и тот же
     * externalCode (ID заказа на сайте). Удалённые в корзину МойСклад в списке не отдаёт.
     *
     * @throws Exception если проверить не удалось или таких документов несколько
     */
    private function findExistingOrderId(Order $order): ?string
    {
        $number = (string) $order->order_number;
        if ($number === '') {
            return null;
        }

        $response = Http::withHeaders([
            'Authorization'   => 'Bearer ' . $this->token,
            'Accept-Encoding' => 'gzip',
        ])->get("{$this->baseURL}/entity/customerorder", ['filter' => "name={$number}", 'limit' => 10]);

        if (! $response->successful()) {
            // Без проверки не создаём: иначе возможен дубль. Задача повторит выгрузку.
            throw new Exception('МойСклад: не удалось проверить, выгружен ли уже заказ. HTTP ' . $response->status());
        }

        $ids = collect($response->json('rows') ?? [])
            ->filter(fn (array $row) => (string) ($row['name'] ?? '') === $number
                && (string) ($row['externalCode'] ?? '') === (string) $order->id)
            ->pluck('id')
            ->values();

        if ($ids->count() > 1) {
            throw new Exception("МойСклад: заказ {$number} выгружен несколько раз, новый не создаём. Лишний документ нужно удалить в МойСклад.");
        }

        return $ids->first();
    }

    /**
     * Позиции без uuid варианта (товар не синхронизирован с МойСклад)
     * тихо пропускаются в buildPositions(). Логируем это явно как
     * предупреждение — иначе в МойСклад уйдёт заказ с неполным составом
     * без каких-либо следов проблемы.
     */
    private function logIncompletePositionsIfAny(Order $order, array $positions): void
    {
        $totalItems = $order->items->count();
        $skippedItems = $order->items->filter(fn ($item) => ! $item->moyskladAssortment());

        // Позиции с одним товаром объединяются, поэтому строк может быть меньше, чем позиций заказа:
        // неполным считаем состав, только если не хватает товара с uuid.
        if ($totalItems > 0 && $skippedItems->isNotEmpty()) {

            Log::warning('MoySklad: заказ выгружается с неполным составом — часть позиций не синхронизирована', [
                'order_id'      => $order->id,
                'total_items'   => $totalItems,
                'synced_items'  => $totalItems - $skippedItems->count(),
                'skipped_items' => $skippedItems->map(fn ($item) => [
                    'order_item_id' => $item->id,
                    'product_id'    => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'product_name'  => $item->product?->name,
                ])->values()->all(),
            ]);
        }
    }

    // -------------------------------------------------------------------------
    // Вспомогательные методы
    // -------------------------------------------------------------------------

    /**
     * Получить meta первого юрлица из МойСклад.
     *
     * @return array
     *
     * @throws Exception
     */
    /**
     * Meta основного (первого) склада аккаунта. Кэшируется на 10 минут; при ошибке
     * МойСклад возвращает null — заказ тогда выгружается без склада.
     */
    private function getStoreMeta(): ?array
    {
        return \Illuminate\Support\Facades\Cache::remember('moysklad:default-store-meta', 600, function () {
            $response = Http::withHeaders([
                'Authorization'   => 'Bearer ' . $this->token,
                'Accept-Encoding' => 'gzip',
            ])->get("{$this->baseURL}/entity/store", ['limit' => 1]);

            return $response->successful() ? $response->json('rows.0.meta') : null;
        });
    }

    public function getOrganizationMeta(): array
    {
        $response = Http::withHeaders([
            'Authorization'   => 'Bearer ' . $this->token,
            'Accept-Encoding' => 'gzip',
        ])->get("{$this->baseURL}/entity/organization", ['limit' => 1]);

        if (! $response->successful() || empty($response->json('rows'))) {
            throw new Exception('МойСклад: не удалось получить юрлицо (organization).');
        }

        return $response->json('rows.0.meta');
    }

    /**
     * Найти meta статуса документа «Заказ покупателя» в МойСклад, название
     * которого совпадает с label() текущего статуса заказа на сайте.
     * Список статусов кэшируется на 10 минут — он специфичен для аккаунта
     * и почти никогда не меняется, а дёргать API на каждый pushOrder()
     * избыточно.
     *
     * @return array|null meta статуса, либо null если совпадения не нашлось
     *                     (аккаунт МойСклад не настроен под наши статусы)
     */
    private function resolveStateMeta(\App\Enums\OrderStatus $status, bool $paid = false): ?array
    {
        $states = \Illuminate\Support\Facades\Cache::remember(
            'moysklad:customerorder:states',
            600,
            function () {
                $response = Http::withHeaders([
                    'Authorization'   => 'Bearer ' . $this->token,
                    'Accept-Encoding' => 'gzip',
                ])->get("{$this->baseURL}/entity/customerorder/metadata");

                if (! $response->successful()) {
                    return [];
                }

                return collect($response->json('states') ?? [])
                    ->mapWithKeys(fn ($state) => [$state['name'] => $state['meta']])
                    ->all();
            }
        );

        // В аккаунте МойСклад статус «Согласован» называется «Подтвержден».
        $aliases = [\App\Enums\OrderStatus::APPROVED->value => 'Подтвержден'];

        // Новый оплаченный заказ показываем в МойСклад как «Оплачен».
        if ($paid && $status === \App\Enums\OrderStatus::NEW && isset($states['Оплачен'])) {
            return $states['Оплачен'];
        }

        return $states[$status->label()] ?? $states[$aliases[$status->value] ?? ''] ?? null;
    }

    /**
     * Собирает дополнительные поля «Заказа покупателя» из существующих
     * атрибутов аккаунта МойСклад.
     *
     * @return array<int, array{meta: array, value: bool|string}>
     */
    private function buildCustomAttributes(Order $order): array
    {
        $metas = $this->resolveCustomAttributeMetas();
        $attributes = [];

        if ($order->no_receipt && isset($metas['Чек не пробивать'])) {
            $attributes[] = [
                'meta' => $metas['Чек не пробивать'],
                'value' => true,
            ];
        }

        if ($order->export_country && isset($metas['Страна экспорта'])) {
            $attributes[] = [
                'meta' => $metas['Страна экспорта'],
                'value' => $this->exportCountryLabel($order->export_country),
            ];
        }

        // Служба доставки и треки — строковые поля. Пустые значения не отправляем:
        // МойСклад сохранит то, что уже записано в документе.
        $stringValues = [
            'Служба доставки' => $this->deliveryServiceLabel($order),
            'Трек номер' => $this->trackingNumber($order),
            'Трек номер ПР' => $this->postTrackingNumber($order),
        ];

        foreach ($stringValues as $name => $value) {
            if ($value !== null && $value !== '' && isset($metas[$name])) {
                $attributes[] = [
                    'meta' => $metas[$name],
                    'value' => $value,
                ];
            }
        }

        return $attributes;
    }

    /**
     * Текст поля «Служба доставки» в том же виде, как его заполняли раньше:
     * первая строка — способ оплаты, вторая — способ доставки.
     */
    private function deliveryServiceLabel(Order $order): ?string
    {
        $payment = config('free_shipping.payment_methods')[(string) $order->payment_method] ?? null;
        $delivery = $order->deliveryMethod?->name ?: $order->legacy_delivery_method;

        $lines = array_values(array_filter([$payment, $delivery], fn ($line) => filled($line)));

        return $lines === [] ? null : implode("\n", $lines);
    }

    /**
     * Общий трек-номер заказа. Номер СДЭК заявки, созданной с сайта, лежит в
     * cdek_orders, а не в orders.tracking_number, поэтому ищем по цепочке.
     */
    private function trackingNumber(Order $order): ?string
    {
        $legacy = is_array($order->legacy_meta) ? $order->legacy_meta : [];

        $candidates = [
            $order->tracking_number,
            $order->yandexOrder?->tracking_number,
            $order->cdekOrder?->cdek_number,
            $legacy['cdek_track_number'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (filled($candidate)) {
                return trim((string) $candidate);
            }
        }

        return null;
    }

    /**
     * Трек Почты России: отдельное поле заказа, а для способов доставки Почты России
     * и международных отправлений — общий трек (как заполнено в МойСклад раньше).
     */
    private function postTrackingNumber(Order $order): ?string
    {
        $legacy = is_array($order->legacy_meta) ? $order->legacy_meta : [];
        $own = $legacy['russian_post_tracking_number'] ?? $legacy['russian_post_track'] ?? null;
        if (filled($own)) {
            return trim((string) $own);
        }

        $code = (string) ($order->deliveryMethod?->code ?? '');
        if (str_starts_with($code, 'russian_post') || str_starts_with($code, 'international')) {
            return $this->trackingNumber($order);
        }

        return null;
    }

    private function exportCountryLabel(string $country): string
    {
        return [
            'AM' => 'Армения',
            'BY' => 'Беларусь',
            'KZ' => 'Казахстан',
            'KG' => 'Киргизия',
        ][$country] ?? $country;
    }

    /**
     * Возвращает метаданные атрибутов «Заказа покупателя», индексированные
     * по названию. Список кэшируется, поскольку он редко меняется.
     *
     * @return array<string, array>
     */
    private function resolveCustomAttributeMetas(): array
    {
        return \Illuminate\Support\Facades\Cache::remember(
            'moysklad:customerorder:attributes',
            600,
            function () {
                $response = Http::withHeaders([
                    'Authorization' => 'Bearer ' . $this->token,
                    'Accept-Encoding' => 'gzip',
                ])->get("{$this->baseURL}/entity/customerorder/metadata/attributes");

                if (! $response->successful()) {
                    Log::warning('MoySklad: не удалось получить метаданные атрибутов заказа', [
                        'status' => $response->status(),
                        'body' => $response->body(),
                    ]);

                    return [];
                }

                return collect($response->json('rows') ?? [])
                    ->filter(fn (array $attribute) => isset($attribute['name'], $attribute['meta']))
                    ->mapWithKeys(fn (array $attribute) => [$attribute['name'] => $attribute['meta']])
                    ->all();
            }
        );
    }

    /**
     * Найти или создать контрагента в МойСклад и вернуть его meta.
     *
     * Поиск идёт по email или телефону. Если не найден — создаётся новый.
     *
     * @param  Order  $order
     * @return array
     *
     * @throws Exception
     */
    private function resolveAgentMeta(Order $order): array
    {
        $counterpartyService = new CounterpartyService();

        return $counterpartyService->findOrCreateMeta($order);
    }

    /**
     * Сформировать массив позиций заказа для МойСклад.
     *
     * @param  Order  $order
     * @return array
     */
    private function buildPositions(Order $order): array
    {
        $positions = [];

        // Резерв (на время проверки оплаты): полное количество, пока заказ
        // активен. Для отменённых/доставленных — 0. Когда оплата подтверждена,
        // создаётся отгрузка (DemandService::shipOrder()), и резерв превращается
        // в списание. Отмена (в т.ч. автоотмена через 2 часа) снимает резерв.
        $isActive = ! in_array($order->status, [
            \App\Enums\OrderStatus::CANCELLED,
            \App\Enums\OrderStatus::DELIVERED,
        ], true);

        foreach ($order->items as $item) {
            $assortment = $item->moyskladAssortment();

            // Если нет UUID варианта/товара в МС — пропускаем с предупреждением
            if (! $assortment) {
                Log::warning('MoySklad: позиция пропущена — нет uuid варианта', [
                    'order_id'          => $order->id,
                    'order_item_id'     => $item->id,
                    'product_variant_id'=> $item->product_variant_id,
                ]);
                continue;
            }

            $priceKopecks = (int) round((float) $item->price * 100);

            // price в order_items — уже итоговая цена за единицу (после скидок и
            // промокода), а discount — лишь справочная сумма скидки. Отправляем
            // итоговую цену без скидки, чтобы сумма заказа в МойСклад совпадала с сайтом.
            $discountPct = 0;

            $positions[] = [
                'assortment' => [
                    'meta' => [
                        'href'      => "{$this->baseURL}/entity/{$assortment['type']}/{$assortment['uuid']}",
                        'type'      => $assortment['type'],
                        'mediaType' => 'application/json',
                    ],
                ],
                // Цена в копейках
                'price'    => $priceKopecks,
                'quantity' => (float) $item->quantity,
                // Скидка в процентах (0 если нет скидки)
                'discount' => $discountPct,
                'reserve'  => $isActive ? (float) $item->quantity : 0,
                // Ставка товара из МойСклад (у варианта — родительского товара).
                'vat'        => $item->product?->receiptVat() ?? self::defaultVat(),
                'vatEnabled' => true,
            ];
        }

        // Один товар — одна строка: подарок с тем же товаром, что и в заказе, не должен идти второй строкой.
        return $this->mergePositionsByAssortment($positions);
    }

    /**
     * Собрать адрес доставки в строку для поля shipmentAddress.
     *
     * @param  Order  $order
     * @return string|null
     */
    private function buildShipmentAddress(Order $order): ?string
    {
        $addr = $order->address;

        if (! $addr) {
            return null;
        }

        $parts = array_filter([
            $addr->postal_code,
            $addr->country,
            $addr->region,
            $addr->city,
            $addr->address,
            $addr->house ?? null,
            $addr->apartment ? 'кв. ' . $addr->apartment : null,
        ]);

        return implode(', ', $parts) ?: null;
    }

    /**
     * Сформировать комментарий к заказу.
     *
     * @param  Order  $order
     * @return string
     */
    private function buildDescription(Order $order): string
    {
        $parts = [];

        if ($order->notes) {
            $parts[] = 'Примечание: ' . $order->notes;
        }

        if ($order->deliveryMethod?->name) {
            $parts[] = 'Доставка: ' . $order->deliveryMethod->name;
        }

        if ($order->payment_method) {
            $parts[] = 'Оплата: ' . $order->payment_method;
        }

        return implode(' | ', $parts);
    }
}
