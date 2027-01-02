<?php

namespace App\Services\Delivery\Pochta;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Jobs\PushOrderTracksToMoySkladJob;
use App\Models\Country;
use App\Models\Order;
use App\Models\PochtaBatch;
use App\Models\PochtaHiddenOrder;
use App\Models\PochtaShipment;
use App\Services\Delivery\Cdek\CdekParcel;
use App\Services\Delivery\PochtaDeliveryService;
use App\Services\Order\OrderCreationService;
use App\Services\Order\OrderHistoryService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Оформление отправлений Почты России из админки: заказ → «Новые» кабинета Почты → партия → Ф103 → приём в отделении.
 *
 * Работает через API «Отправка» (otpravka-api.pochta.ru), тот же, что считает тарифы на сайте.
 * Всё, что создаёт записи в Почте, вызывается только по действию менеджера. Удалить отправление из Почты можно,
 * пока оно в «Новых»; партию Почта не отменяет, поэтому её формирование — отдельное подтверждаемое действие.
 *
 * Трек (ШПИ) попадает в заказ и к клиенту, а заказ получает «Отгружен», только когда партию приняли в отделении
 * (статус партии ACCEPTED/SENT): до этого посылка ещё у нас. Когда Почта вручила посылку получателю, заказ
 * становится «Доставлен»; возврат статус заказа не меняет: что с ним делать, решает менеджер.
 */
class PochtaShipmentService
{
    /** Статусы заказа, в которых отправление уже не нужно: заказ закрыт, отменён или возвращён. */
    private const CLOSED_ORDER_STATUSES = [
        OrderStatus::CANCELLED, OrderStatus::DELIVERED, OrderStatus::PRODUCT_RETURN, OrderStatus::RETURN_PAYMENT,
    ];

    /** Заказ в этих статусах получает «Отгружен», когда партию приняли в отделении. */
    private const SHIPPABLE_ORDER_STATUSES = [OrderStatus::NEW, OrderStatus::APPROVED, OrderStatus::PROCESSING];

    /** Часть адреса получателя → поле API. Пустые части не отправляем. */
    private const ADDRESS_PARTS = [
        'street' => 'street-to', 'house' => 'house-to', 'room' => 'room-to', 'building' => 'building-to',
        'corpus' => 'corpus-to', 'letter' => 'letter-to', 'slash' => 'slash-to', 'location' => 'location-to',
        'area' => 'area-to', 'hotel' => 'hotel-to',
    ];

    /** Время последней неудачи запроса точки сдачи: минуту черновики идут без неё. */
    private ?float $pointFailedAt = null;

    public function __construct(private PochtaDeliveryService $delivery)
    {
    }

    // ------------------------------------------------------------------ состояние заказа

    public function isPochtaOrder(Order $order): bool
    {
        return in_array($order->loadMissing('deliveryMethod')->deliveryMethod?->code, PochtaDeliveryService::METHOD_CODES, true);
    }

    /** Почему по заказу нельзя создать отправление, или null. */
    public function blocker(Order $order): ?string
    {
        if (! $this->isPochtaOrder($order)) {
            return 'Для заказа не выбрана доставка Почтой России.';
        }
        if (! $this->delivery->enabled()) {
            return 'Интеграция с Почтой России не настроена.';
        }
        if (! $order->isPaid()) {
            return 'Отправление создаётся только после успешной оплаты.';
        }
        if (in_array($order->status, self::CLOSED_ORDER_STATUSES, true)) {
            return 'Заказ закрыт или отменён: отправление не создаётся.';
        }

        return null;
    }

    /**
     * Точка сдачи аккаунта: индекс, который Почта ждёт в `postoffice-code`. Если индекс задан в настройках — он,
     * иначе первая действующая точка из личного кабинета (GET /1.0/user-shipping-points).
     *
     * mail_types — виды, которые Почта подключила к точке сдачи (null — точка задана в настройках, список неизвестен).
     *
     * @return array{index: string, address: ?string, mail_types: ?array<int, string>}
     */
    public function shippingPoint(): array
    {
        $configured = preg_replace('/\D/', '', (string) $this->delivery->setting('index_from'));
        if ($configured !== '') {
            return ['index' => $configured, 'address' => null, 'mail_types' => null];
        }

        return Cache::remember('pochta:shipping-point:v2', now()->addHour(), function () {
            $result = $this->delivery->client()->request('GET', '/1.0/user-shipping-points');
            if (! $result['successful']) {
                throw new PochtaShipmentException('Не удалось получить точку сдачи из личного кабинета Почты России.', 502);
            }

            $point = collect((array) $result['data'])
                ->first(fn ($item) => is_array($item) && ($item['enabled'] ?? false) && ! ($item['temporary'] ?? false) && filled($item['operator-postcode'] ?? null));
            if (! $point) {
                throw new PochtaShipmentException('В личном кабинете Почты России нет действующей точки сдачи.', 422);
            }

            $types = array_values(array_filter((array) ($point['available-mail-types'] ?? [])));

            return ['index' => (string) $point['operator-postcode'], 'address' => $point['ops-address'] ?? null, 'mail_types' => $types ?: null];
        });
    }

    /**
     * Почему вид отправления нельзя выбрать для этого заказа, или null.
     *
     * @param  array<string, mixed>  $type
     * @param  array{index: string, mail_types: ?array<int, string>}|null  $point
     */
    private function typeUnavailable(array $type, ?array $point): ?string
    {
        if (! $type['applies']) {
            return $type['scope'] === 'intl' ? 'только за границу' : 'только по России';
        }
        $connected = $point['mail_types'] ?? null;
        if ($connected && ! in_array($type['mail_type'], $connected, true)) {
            return 'не подключён Почтой для точки сдачи '.$point['index'];
        }

        return null;
    }

    // ------------------------------------------------------------------ черновик отправления

    /**
     * Что подставить в форму «Создать отправление»: вид отправления, вес, ценность, получатель, адрес и таможенная
     * декларация. Менеджер правит всё; заказы без данных доставки (созданные в админке) тоже получают разумные значения.
     *
     * @return array<string, mixed>
     */
    public function draft(Order $order): array
    {
        $order->loadMissing(['deliveryMethod', 'address', 'items.product', 'items.variant', 'client.profile']);

        $code = (string) $order->deliveryMethod?->code;
        $method = (array) $this->delivery->setting('methods.'.$code, []);
        $international = (bool) ($method['international'] ?? false);
        $office = ($method['delivery_type'] ?? null) === 'office';
        $postamat = ($method['delivery_type'] ?? null) === 'postamat';
        $delivery = is_array($order->delivery_data) ? $order->delivery_data : [];
        $address = $order->address;
        $profile = $order->client?->profile;

        $items = $this->parcelItems($order);
        $parcel = $this->delivery->parcel($items);
        $products = $this->delivery->shipmentTypes($code);
        // По умолчанию — вид, который выбрал покупатель; если его нет, первый подходящий по весу из видов этого способа.
        $fits = fn (?array $product) => $product && (! isset($product['max_mass']) || $parcel['mass'] <= $product['max_mass']);
        // У почтомата и отделения один код Почты (ONLINE_PARCEL), поэтому почтомат называем прямо.
        $candidates = collect([$postamat ? 'POSTAMAT' : ($delivery['tariff_code'] ?? null), ...array_column($method['products'] ?? [], 'mail_type')])
            ->filter()->map(fn ($mailType) => $this->delivery->shipmentType($code, (string) $mailType))->filter()->values();
        $chosen = $candidates->first($fits) ?? $candidates->first();

        $declared = ! $international && ($chosen['declared'] ?? false) ? $parcel['declared'] : 0;

        $countryName = trim((string) ($address?->country ?? ''));
        $countryCode = strtoupper((string) ($delivery['destination']['country_code'] ?? $this->countryCodeByName($countryName) ?? ($international ? '' : 'RU')));

        // Индекс почтомата подходит только почтомату. Способ в заказе могли сменить: чужой индекс не подставляем.
        // Пункт СДЭК или Яндекса, оставшийся после смены способа, Почте не подходит вовсе.
        $pvz = in_array($delivery['provider'] ?? 'pochta', ['pochta', ''], true) ? (array) ($delivery['pvz'] ?? []) : [];
        $locker = ($delivery['delivery_type'] ?? null) === 'postamat' ? $pvz : [];
        $point = $postamat ? $locker : ($locker ? [] : $pvz);
        $officeAddress = $point['address'] ?? null;
        // Для покупателя город дописан к адресу постамата («Люберцы, …»), а здесь он в отдельном поле.
        if ($officeAddress !== null && filled($point['city'] ?? null) && str_starts_with($officeAddress, $point['city'].', ')) {
            $officeAddress = substr($officeAddress, strlen($point['city'].', '));
        }
        $rawIndex = trim((string) ($point['code'] ?? ($postamat ? '' : ($delivery['destination']['index'] ?? $address?->postal_code ?? ''))));
        if (! $postamat && $locker && $rawIndex === (string) ($locker['code'] ?? '')) {
            $rawIndex = '';
        }
        // Российский индекс — шесть цифр; зарубежный может быть с буквами и пробелом («SW1A 1AA»), его не трогаем.
        $index = $international ? $rawIndex : preg_replace('/\D/', '', $rawIndex);

        $data = [
            'order_num' => $this->orderNum($order),
            'method_code' => $code,
            'method_name' => $order->deliveryMethod?->name,
            'international' => $international,
            'delivery_type' => $method['delivery_type'] ?? null,
            'to' => $chosen['to'] ?? null,
            // mail_type здесь — значение для формы (код вида из shipment_types), а не код Почты.
            'products' => array_map(fn (array $product) => [
                'mail_type' => $product['code'],
                'name' => $product['name'],
                'to' => $product['to'],
                'max_mass' => $product['max_mass'] ?? null,
                'declared' => (bool) ($product['declared'] ?? false),
                'options' => array_values($product['options'] ?? []),
            ], $products),
            'mail_type' => $chosen['code'] ?? null,
            'dimension_type' => PochtaDeliveryService::lockerSize($parcel['dimension']),
            'mass' => $parcel['mass'],
            'declared_value' => $declared > 0 ? round($declared / 100, 2) : 0,
            'recipient' => [
                'surname' => trim((string) ($address?->recipient_last_name ?: $profile?->last_name)),
                'given_name' => trim((string) ($address?->recipient_first_name ?: $profile?->first_name)),
                'middle_name' => trim((string) ($address?->recipient_middle_name ?: $profile?->middle_name)),
                'phone' => trim((string) ($address?->recipient_phone ?: $profile?->phone ?: $order->client?->phone)),
            ],
            'address' => [
                'type' => $office || $postamat ? 'DEMAND' : 'DEFAULT',
                'country' => $countryName,
                'country_code' => $countryCode,
                'index' => $index,
                'region' => trim((string) ($point['region'] ?? $address?->region)),
                'city' => trim((string) ($point['city'] ?? $address?->city)),
                'line' => trim((string) ($officeAddress ?? $address?->address)),
                'street' => '', 'house' => '', 'room' => '', 'building' => '', 'corpus' => '',
                'letter' => '', 'slash' => '', 'location' => '', 'area' => '', 'hotel' => '',
            ],
            'office' => $office ? ['index' => $index, 'address' => $officeAddress] : null,
            'customs' => $international ? $this->draftCustoms($order) : null,
            'blocker' => $this->blocker($order),
        ];

        // Список «Заказы» строит черновик на каждую строку: если Почта не ответила, не спрашиваем её 50 раз за запрос.
        if ($this->pointFailedAt !== null && $this->pointFailedAt > microtime(true) - 60) {
            $data['shipping_point'] = null;
        } else {
            try {
                $data['shipping_point'] = $this->shippingPoint();
            } catch (Throwable) {
                $this->pointFailedAt = microtime(true);
                $data['shipping_point'] = null;
            }
        }

        // Список один для всех заказов: что к этому не подходит, видно в нём с причиной, но не выбирается.
        foreach ($products as $i => $product) {
            $data['products'][$i]['disabled'] = $this->typeUnavailable($product, $data['shipping_point']);
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function draftCustoms(Order $order): array
    {
        $fallback = (array) $this->delivery->setting('default_package', []);

        return [
            'entries_type' => 'SALE_OF_GOODS',
            'currency' => 'RUB',
            'entries' => $order->items->map(fn ($item) => [
                'description' => trim((string) ($item->product?->name ?? $item->legacy_name ?? 'Товар')),
                'amount' => max(1, (int) $item->quantity),
                'weight' => CdekParcel::measure([
                    'weight' => CdekParcel::firstPositive($item->variant?->weight, $item->product?->weight),
                ], $fallback)['weight'],
                // Рубли за единицу: в копейки переводится при отправке.
                'value' => round((float) $item->price, 2),
                'country_code' => (string) $this->delivery->setting('customs.country', 'RU'),
                'tnved_code' => (string) $this->delivery->setting('customs.tnved', ''),
            ])->values()->all(),
        ];
    }

    /**
     * Вес в граммах и объявленная ценность в копейках по позициям заказа (то же, что считает тариф на сайте).
     *
     * @return array{mass: int, declared: int}
     */
    public function estimate(Order $order): array
    {
        $parcel = $this->delivery->parcel($this->parcelItems($order));

        return ['mass' => $parcel['mass'], 'declared' => $parcel['declared']];
    }

    /**
     * Тариф и срок для строки списка «Заказы» с правками менеджера (вид отправления, вес, ценность, индекс).
     * Ничего не создаёт; ответы Почты кэшируются так же, как при оформлении заказа на сайте.
     *
     * @param  array<string, mixed>  $input  mail_type, mass, declared_value (руб.), index, country_code
     * @return array<string, mixed>|null  null — Почта не знает такого тарифа для направления
     */
    public function quote(Order $order, array $input): ?array
    {
        $order->loadMissing('deliveryMethod');
        if (! $this->isPochtaOrder($order)) {
            throw new \InvalidArgumentException('Для заказа не выбрана доставка Почтой России.');
        }

        $parcel = $this->delivery->parcel($this->parcelItems($order));
        $parcel['mass'] = max(1, (int) ($input['mass'] ?? $parcel['mass']));
        if (array_key_exists('declared_value', $input) && $input['declared_value'] !== null) {
            $parcel['declared'] = (int) round((float) $input['declared_value'] * 100);
        }

        return $this->delivery->quoteProduct((string) $order->deliveryMethod->code, (string) ($input['mail_type'] ?? ''), $parcel, [
            'index' => (string) ($input['index'] ?? ''),
            'country_code' => (string) ($input['country_code'] ?? ''),
        ], (array) ($input['options'] ?? []));
    }

    /** @return array<int, array<string, mixed>> */
    private function parcelItems(Order $order): array
    {
        $order->loadMissing('items.product', 'items.variant');

        return $order->items->map(fn ($item) => [
            'name' => $item->product?->name ?? $item->legacy_name ?? 'Товар',
            'price' => (float) $item->price,
            'quantity' => max(1, (int) $item->quantity),
            'weight' => CdekParcel::firstPositive($item->variant?->weight, $item->product?->weight),
            'length' => CdekParcel::firstPositive($item->variant?->length, $item->product?->length),
            'width' => CdekParcel::firstPositive($item->variant?->width, $item->product?->width),
            'height' => CdekParcel::firstPositive($item->variant?->height, $item->product?->height),
        ])->all();
    }

    // ------------------------------------------------------------------ создание и удаление

    /**
     * Создаёт отправление в «Новых» кабинета Почты. Действие обратимо: пока отправление не попало в партию, его
     * можно удалить (delete()). Если по этому номеру заказа в «Новых» уже есть запись (прошлый запрос оборвался
     * после ответа Почты), она привязывается к заказу, а второе отправление не создаётся.
     *
     * @param  array<string, mixed>  $input  вид отправления, вес, ценность, получатель, адрес, декларация (см. draft())
     * @return array{shipment: PochtaShipment, adopted: bool}
     *
     * @throws PochtaShipmentException
     */
    public function create(Order $order, array $input, ?int $userId = null): array
    {
        if ($reason = $this->blocker($order)) {
            throw new PochtaShipmentException($reason);
        }

        $lock = Cache::lock('pochta:order:'.$order->id, 60);
        if (! $lock->get()) {
            throw new PochtaShipmentException('Отправление для этого заказа уже создаётся. Подождите несколько секунд.', 409);
        }

        try {
            if (PochtaShipment::query()->active()->where('order_id', $order->id)->exists()) {
                throw new PochtaShipmentException('Для заказа уже создано отправление в Почте России.', 409);
            }

            $point = $this->shippingPoint();
            $type = $this->delivery->shipmentType((string) $order->deliveryMethod?->code, (string) ($input['mail_type'] ?? ''));
            if ($type && ($why = $this->typeUnavailable($type, $point))) {
                throw new PochtaShipmentException('«'.$type['name'].'» '.$why.'. Выберите другой тип отправления.');
            }
            $payload = $this->buildPayload($order, $input, $point['index']);

            if ($found = $this->findInBacklog($payload['order-num'])) {
                return ['shipment' => $this->store($order, $payload, $found, $userId), 'adopted' => true];
            }

            $data = $this->call('PUT', '/2.0/user/backlog', [$payload]);
            $created = collect((array) ($data['orders'] ?? []))->first(fn ($row) => is_array($row) && isset($row['result-id']));
            if (! $created) {
                $this->failWithErrors($data, 'Почта России не создала отправление.');
            }

            try {
                return ['shipment' => $this->store($order, $payload, ['id' => (int) $created['result-id'], 'barcode' => $created['barcode'] ?? null], $userId), 'adopted' => false];
            } catch (Throwable $exception) {
                // Запись в Почте уже есть, а у нас сохранить её не удалось: убираем её, иначе повтор создал бы дубль.
                Log::error('Pochta: отправление создано, но не сохранено, удаляю его в Почте', ['order_id' => $order->id, 'error' => $exception->getMessage()]);
                $this->delivery->client()->request('DELETE', '/1.0/backlog', [(int) $created['result-id']]);

                throw $exception;
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Удаляет отправление из «Новых» кабинета Почты. После формирования партии это невозможно.
     *
     * @throws PochtaShipmentException
     */
    public function delete(PochtaShipment $shipment): void
    {
        if (! $shipment->isDeletable() || ! $shipment->backlog_id) {
            throw new PochtaShipmentException('Отправление уже в партии. Удалить его из Почты можно только в кабинете otpravka.pochta.ru, пока партию не приняли в отделении.', 409);
        }

        $result = $this->delivery->client()->request('DELETE', '/1.0/backlog', [(int) $shipment->backlog_id]);
        $data = (array) $result['data'];

        if (! $result['successful']) {
            throw new PochtaShipmentException($this->failureText($result, 'Почта России не удалила отправление.'), $result['status'] >= 500 ? 502 : 422);
        }

        $removed = in_array((int) $shipment->backlog_id, array_map('intval', (array) ($data['result-ids'] ?? [])), true);
        // Записи уже нет в Почте (её удалили в кабинете): у нас она тоже не нужна.
        $gone = collect((array) ($data['errors'] ?? []))->contains(fn ($error) => ($error['error-code'] ?? null) === 'NOT_FOUND');
        if (! $removed && ! $gone) {
            $this->failWithErrors($data, 'Почта России не удалила отправление.');
        }

        // Запись остаётся во вкладке «Удалённые»; повторное создание по этому заказу её перезапишет.
        $shipment->update(['state' => PochtaShipment::DELETED, 'last_error' => null]);
    }

    /** Отправление в «Новых» с таким номером заказа: прошлый запрос мог оборваться после ответа Почты. */
    private function findInBacklog(string $orderNum): ?array
    {
        $result = $this->delivery->client()->request('GET', '/1.0/backlog/search', query: ['query' => $orderNum]);
        if (! $result['successful']) {
            // Поиск не отвечает — не гадаем: создание без проверки может дать дубль.
            throw new PochtaShipmentException($this->failureText($result, 'Не удалось проверить «Новые» в кабинете Почты России.'), 502);
        }

        return collect((array) $result['data'])->first(
            fn ($row) => is_array($row) && ($row['order-num'] ?? null) === $orderNum && ! ($row['is-deleted'] ?? false) && isset($row['id']),
        );
    }

    /** @param array<string, mixed> $remote  id и barcode отправления в Почте */
    private function store(Order $order, array $payload, array $remote, ?int $userId): PochtaShipment
    {
        // Одна запись на заказ: удалённое раньше отправление («Удалённые») перезаписывается новым.
        // Заказ убирали из списка, а отправление всё же создали из карточки: он снова на виду.
        PochtaHiddenOrder::query()->where('order_id', $order->id)->delete();

        return PochtaShipment::query()->updateOrCreate(['order_id' => $order->id], [
            'backlog_id' => (int) $remote['id'],
            'order_num' => $payload['order-num'],
            'barcode' => filled($remote['barcode'] ?? null) ? (string) $remote['barcode'] : null,
            'state' => PochtaShipment::CREATED,
            'mail_type' => $remote['mail-type'] ?? $payload['mail-type'],
            'mail_category' => $remote['mail-category'] ?? $payload['mail-category'],
            'mass' => (int) ($remote['mass'] ?? $payload['mass']),
            'declared_value' => (int) ($remote['insr-value'] ?? $payload['insr-value'] ?? 0),
            'request' => $payload,
            'batch_name' => null,
            'last_error' => null,
            'shipped_at' => null,
            'created_by' => $userId,
        ]);
    }

    // ------------------------------------------------------------------ тело запроса

    /**
     * Тело заказа для PUT /2.0/user/backlog. Проверяет всё, что Почта всё равно отклонила бы, чтобы менеджер увидел
     * причину сразу и по-русски.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws PochtaShipmentException
     */
    public function buildPayload(Order $order, array $input, string $postofficeCode): array
    {
        $order->loadMissing('deliveryMethod');
        $method = $this->isPochtaOrder($order) ? (array) $this->delivery->setting('methods.'.$order->deliveryMethod->code, []) : [];
        if ($method === []) {
            throw new PochtaShipmentException('Для заказа не выбрана доставка Почтой России.');
        }
        $international = (bool) ($method['international'] ?? false);
        $problems = [];

        $product = $this->delivery->shipmentType((string) $order->deliveryMethod->code, (string) ($input['mail_type'] ?? ''));
        if (! $product) {
            throw new PochtaShipmentException('Вид отправления не подходит для выбранного способа доставки.');
        }

        $options = array_values(array_unique((array) ($input['options'] ?? [])));
        if (array_diff($options, $product['options'] ?? [])) {
            $problems[] = sprintf('Не все выбранные отметки подходят для «%s». Откройте опции заказа и снимите лишние.', $product['name']);
        }

        $mass = (int) ($input['mass'] ?? 0);
        if ($mass < 1) {
            $problems[] = 'Укажите вес отправления в граммах.';
        } elseif (isset($product['max_mass']) && $mass > $product['max_mass']) {
            $problems[] = sprintf('Вес %d г больше допустимого для «%s» (%d г). Выберите другой вид отправления.', $mass, $product['name'], $product['max_mass']);
        }

        $declared = (int) round((float) ($input['declared_value'] ?? 0) * 100);
        $withDeclared = ! $international && ($product['declared'] ?? false);
        if ($withDeclared && $declared < 1) {
            $problems[] = 'Для этого вида отправления нужна объявленная ценность.';
        }

        $recipient = (array) ($input['recipient'] ?? []);
        $surname = trim((string) ($recipient['surname'] ?? ''));
        $given = trim((string) ($recipient['given_name'] ?? ''));
        $middle = trim((string) ($recipient['middle_name'] ?? ''));
        if ($surname === '' || $given === '') {
            $problems[] = 'Укажите фамилию и имя получателя.';
        }
        $phone = preg_replace('/\D/', '', (string) ($recipient['phone'] ?? ''));
        if (strlen($phone) < 10) {
            $problems[] = 'Укажите телефон получателя (не меньше 10 цифр).';
        }

        $address = (array) ($input['address'] ?? []);
        $clean = fn (string $key) => trim((string) ($address[$key] ?? ''));
        $city = $clean('city');
        $region = $clean('region') ?: $city;
        if ($city === '') {
            $problems[] = 'Укажите населённый пункт получателя.';
        }

        $payload = [
            'order-num' => $this->orderNum($order),
            'mail-type' => $product['mail_type'],
            'mail-category' => PochtaDeliveryService::mailCategory($product, $withDeclared),
            'mass' => $mass,
            'fragile' => false,
            'tariff-count' => 1,
            'postoffice-code' => $postofficeCode,
            'recipient-name' => trim(implode(' ', array_filter([$surname, $given, $middle]))),
            'surname' => $surname,
            'given-name' => $given,
            'tel-address' => (int) $phone,
            'place-to' => $city,
            'region-to' => $region,
        ];
        if ($middle !== '') {
            $payload['middle-name'] = $middle;
        }
        if ($withDeclared && $declared > 0) {
            $payload['insr-value'] = $declared;
        }
        // Отметку «Курьер» при создании не передаём: «Курьер онлайн» с ней Почта отклоняет (UNEXPECTED_COURIER_FLAG).
        $payload = array_merge($payload, PochtaDeliveryService::optionFields($product, $options));

        if ($international) {
            $country = strtoupper($clean('country_code'));
            $direct = $country !== '' && $country !== 'RU' ? config('pochta_countries.'.$country) : null;
            if (! $direct) {
                $problems[] = 'Выберите страну получателя: Почта России не оформляет отправление в эту страну.';
            }
            $postcode = $clean('index');
            if ($postcode === '') {
                $problems[] = 'Укажите почтовый индекс получателя.';
            }
            if ($clean('street') === '') {
                $problems[] = 'Укажите адрес получателя (улица, дом).';
            }

            $payload += [
                'mail-direct' => (int) $direct,
                'str-index-to' => $postcode,
                'address-type-to' => 'DEFAULT',
                'transport-type' => $product['transport'] ?? 'SURFACE',
                // Международный адрес часто идёт одной строкой, а «дом» Почта требует всегда.
                'house-to' => $clean('house') !== '' ? $clean('house') : '-',
            ];
            if ($product['mail_type'] === 'EMS') {
                $payload['with-goods'] = true;
            }
            $payload['customs-declaration'] = $this->customsDeclaration((array) ($input['customs'] ?? []), $problems);
        } else {
            $index = preg_replace('/\D/', '', $clean('index'));
            if (strlen($index) !== 6) {
                $problems[] = $product['to'] === 'postamat' ? 'Выберите постамат: нажмите карандаш у получателя.' : 'Укажите шестизначный почтовый индекс получателя.';
            }
            $type = $product['to'] === 'address' ? 'DEFAULT' : 'DEMAND';
            if ($type === 'DEFAULT' && ($clean('street') === '' || $clean('house') === '')) {
                $problems[] = 'Для курьерской доставки нужны улица и дом: нажмите «Проверить адрес» или впишите их.';
            }
            if ($region === '') {
                $problems[] = 'Укажите регион получателя.';
            }

            $payload += [
                'mail-direct' => (int) config('pochta_countries.RU', 643),
                'index-to' => (int) $index,
                'address-type-to' => $type,
            ];
            if ($product['to'] === 'postamat' || ($product['point_data'] ?? false)) {
                // Почтомат Почта узнаёт по этому полю, а не по индексу, и требует размер ячейки.
                $payload['ecom-data'] = ['delivery-point-index' => $index];
                $size = (string) ($input['dimension_type'] ?? '') ?: PochtaDeliveryService::lockerSize($this->delivery->parcel($this->parcelItems($order))['dimension']);
                if (! $size) {
                    $problems[] = 'Посылка не входит ни в одну ячейку почтомата. Выберите размер ячейки вручную или другой тип отправления.';
                }
                $payload['dimension-type'] = $size;
            }
        }

        // До востребования и в почтомат улица и дом получателя не нужны: это адрес отделения или почтомата.
        foreach (($payload['address-type-to'] === 'DEMAND' ? [] : self::ADDRESS_PARTS) as $part => $field) {
            if (! isset($payload[$field]) && $clean($part) !== '') {
                $payload[$field] = $clean($part);
            }
        }

        if ($problems) {
            throw new PochtaShipmentException(count($problems) === 1 ? $problems[0] : 'Проверьте данные отправления.', 422, array_values(array_unique($problems)));
        }

        return $payload;
    }

    /**
     * Таможенная декларация международного отправления.
     *
     * @param  array<string, mixed>  $customs
     * @param  array<int, string>  $problems
     * @return array<string, mixed>
     */
    private function customsDeclaration(array $customs, array &$problems): array
    {
        $entries = [];
        foreach (array_values((array) ($customs['entries'] ?? [])) as $number => $entry) {
            $label = 'Декларация, позиция '.($number + 1).': ';
            $description = trim((string) ($entry['description'] ?? ''));
            $tnved = preg_replace('/\D/', '', (string) ($entry['tnved_code'] ?? ''));
            $origin = strtoupper(trim((string) ($entry['country_code'] ?? 'RU'))) ?: 'RU';
            $amount = (int) ($entry['amount'] ?? 0);
            $weight = (int) ($entry['weight'] ?? 0);

            if ($description === '') {
                $problems[] = $label.'укажите наименование товара.';
            }
            if (strlen($tnved) < 6 || strlen($tnved) > 10) {
                $problems[] = $label.'укажите код ТН ВЭД (от 6 до 10 цифр).';
            }
            if ($amount < 1) {
                $problems[] = $label.'укажите количество.';
            }
            if ($weight < 1) {
                $problems[] = $label.'укажите вес в граммах.';
            }
            if (! config('pochta_countries.'.$origin)) {
                $problems[] = $label.'неизвестная страна происхождения.';
            }

            $entries[] = [
                'description' => $description,
                'tnved-code' => $tnved,
                'amount' => $amount,
                'weight' => $weight,
                // Цена за единицу в копейках, как в справочнике Почты.
                'value' => (int) round((float) ($entry['value'] ?? 0) * 100),
                'country-code' => (int) config('pochta_countries.'.$origin, 0),
            ];
        }
        if (! $entries) {
            $problems[] = 'Для международного отправления нужна таможенная декларация: добавьте хотя бы одну позицию.';
        }

        return [
            'currency' => 'RUB',
            'entries-type' => (string) ($customs['entries_type'] ?? 'SALE_OF_GOODS') ?: 'SALE_OF_GOODS',
            'customs-entries' => $entries,
        ];
    }

    // ------------------------------------------------------------------ партии

    /**
     * Собирает партию из отправлений в «Новых». Почта сама делит их на несколько партий, если вид или категория
     * отличаются. ШПИ присваивается при формировании, поэтому каждое отправление читается из Почты заново.
     *
     * @param  array<int, int>  $shipmentIds
     * @return array{batches: array<int, PochtaBatch>, moved: int, errors: array<int, string>}
     *
     * @throws PochtaShipmentException
     */
    public function createBatch(array $shipmentIds, ?string $sendingDate = null, ?int $userId = null): array
    {
        $shipments = PochtaShipment::query()->whereIn('id', array_unique($shipmentIds))->orderBy('id')->get();
        if ($shipments->isEmpty() || $shipments->count() !== count(array_unique($shipmentIds))) {
            throw new PochtaShipmentException('Выберите отправления для партии: часть записей не найдена.');
        }
        $deleted = $shipments->where('state', PochtaShipment::DELETED);
        if ($deleted->isNotEmpty()) {
            throw new PochtaShipmentException('Эти отправления удалены из Почты: '.$deleted->pluck('order_num')->implode(', ').'. Создайте их заново.', 409);
        }
        $busy = $shipments->reject(fn (PochtaShipment $shipment) => $shipment->isDeletable() && $shipment->backlog_id);
        if ($busy->isNotEmpty()) {
            throw new PochtaShipmentException('Эти заказы уже в партии: '.$busy->pluck('order_num')->implode(', ').'.', 409);
        }

        $date = $sendingDate ? Carbon::parse($sendingDate)->startOfDay() : null;
        if ($date && $date->lt(now()->startOfDay())) {
            throw new PochtaShipmentException('Дата сдачи в отделение не может быть в прошлом.');
        }

        $lock = Cache::lock('pochta:batch', 120);
        if (! $lock->get()) {
            throw new PochtaShipmentException('Партия уже формируется. Подождите минуту.', 409);
        }

        try {
            $ids = $shipments->pluck('backlog_id')->map(fn ($id) => (int) $id)->values()->all();
            $data = $this->call('POST', '/1.0/user/shipment', $ids, $date ? ['sending-date' => $date->toDateString()] : []);

            $moved = array_map('intval', (array) ($data['result-ids'] ?? []));
            $errors = $this->errorTexts($data);
            if (! $moved) {
                $this->failWithErrors($data, 'Почта России не сформировала партию.');
            }

            $batches = [];
            foreach ((array) ($data['batches'] ?? []) as $row) {
                if (! is_array($row) || ! filled($row['batch-name'] ?? null)) {
                    continue;
                }
                $batches[(string) $row['batch-name']] = PochtaBatch::query()->updateOrCreate(['name' => (string) $row['batch-name']], [
                    'sending_date' => $date?->toDateString() ?? $this->batchDate($row),
                    'mail_type' => $row['mail-type'] ?? null,
                    'mail_category' => $row['mail-category'] ?? null,
                    'shipments_count' => (int) ($row['shipment-count'] ?? 0),
                    'status' => $row['batch-status'] ?? 'CREATED',
                    'synced_at' => now(),
                    'created_by' => $userId,
                ]);
            }

            foreach ($shipments->values() as $position => $shipment) {
                if (in_array((int) $shipment->backlog_id, $moved, true)) {
                    $this->placeInBatch($shipment, $batches);
                } else {
                    // Почта не взяла это отправление: причина остаётся на нём, оно по-прежнему в «Новых».
                    $shipment->update(['last_error' => implode(' ', $this->errorTexts($data, $position)) ?: null]);
                }
            }

            return ['batches' => array_values($batches), 'moved' => count($moved), 'errors' => $errors];
        } finally {
            $lock->release();
        }
    }

    /** Читает отправление из Почты: у него теперь есть ШПИ и имя партии. */
    private function placeInBatch(PochtaShipment $shipment, array $batches): void
    {
        $info = $this->shipmentInfo((int) $shipment->backlog_id);
        $name = $info['batch-name'] ?? (count($batches) === 1 ? array_key_first($batches) : null);

        $shipment->update([
            'state' => PochtaShipment::IN_BATCH,
            'batch_name' => $name,
            'barcode' => filled($info['barcode'] ?? null) ? (string) $info['barcode'] : $shipment->barcode,
            'last_error' => $name === null ? 'Партия сформирована, но Почта не назвала её для этого заказа. Нажмите «Обновить» на вкладке «Партии».' : null,
        ]);
    }

    /** @return array<string, mixed>|null */
    private function shipmentInfo(int $backlogId): ?array
    {
        $result = $this->delivery->client()->request('GET', '/1.0/shipment/'.$backlogId);

        return $result['successful'] && is_array($result['data']) && $result['data'] !== [] ? $result['data'] : null;
    }

    private function batchDate(array $row): ?string
    {
        $date = (string) ($row['list-number-date'] ?? '');

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $date) ? substr($date, 0, 10) : null;
    }

    /** Новый день сдачи в отделение. Почта меняет его, пока партию не приняли. */
    public function changeSendingDate(PochtaBatch $batch, string $date): PochtaBatch
    {
        $day = Carbon::parse($date)->startOfDay();
        if ($day->lt(now()->startOfDay())) {
            throw new PochtaShipmentException('Дата сдачи в отделение не может быть в прошлом.');
        }
        if ($batch->isHandedOver()) {
            throw new PochtaShipmentException('Партию уже приняли в отделении: дату не изменить.', 409);
        }

        $data = $this->call('POST', sprintf('/1.0/batch/%s/sending/%d/%d/%d', rawurlencode($batch->name), $day->year, $day->month, $day->day));
        $this->failIfErrorCode($data, 'Почта России не изменила дату сдачи.');

        $batch->update(['sending_date' => $day->toDateString()]);

        return $batch->refresh();
    }

    /**
     * Электронная Ф103: Почта отправляет её в отделение по e-mail. Деньги с онлайн-баланса здесь не списываются
     * (параметр useOnlineBalance не передаётся), оплата остаётся на усмотрение сотрудников.
     */
    public function checkin(PochtaBatch $batch): PochtaBatch
    {
        $data = $this->call('POST', '/1.0/batch/'.rawurlencode($batch->name).'/checkin');
        $this->failIfErrorCode($data, 'Почта России не отправила электронную Ф103.');
        if (! ($data['f103-sent'] ?? false)) {
            throw new PochtaShipmentException('Почта России не подтвердила отправку электронной Ф103.', 502);
        }

        $batch->update(['f103_sent_at' => now()]);

        return $batch->refresh();
    }

    /**
     * «Вернуть в Новые»: Почта переносит заказы из партии обратно в «Новые» (POST /1.0/user/backlog), пока партия
     * в статусе CREATED. ШПИ у заказа остаётся. Опустевшую партию Почта удаляет сама — тогда убираем и нашу запись.
     *
     * @return array{batch: ?PochtaBatch, returned: int, errors: array<int, string>}
     *
     * @throws PochtaShipmentException
     */
    public function returnToBacklog(PochtaBatch $batch): array
    {
        if ($batch->status !== 'CREATED') {
            throw new PochtaShipmentException('Вернуть заказы можно только из партии, которую ещё не начали принимать в отделении.', 409);
        }
        $shipments = $batch->shipments()->where('state', PochtaShipment::IN_BATCH)->orderBy('id')->get();
        if ($shipments->isEmpty()) {
            throw new PochtaShipmentException('В партии нет заказов, которые можно вернуть.', 409);
        }

        $lock = Cache::lock('pochta:batch', 120);
        if (! $lock->get()) {
            throw new PochtaShipmentException('С партиями уже идёт работа. Подождите минуту.', 409);
        }

        try {
            // В спецификации тело — массив строк.
            $data = $this->call('POST', '/1.0/user/backlog', $shipments->map(fn (PochtaShipment $shipment) => (string) $shipment->backlog_id)->values()->all());
            $returned = array_map('intval', (array) ($data['result-ids'] ?? []));
            if (! $returned) {
                $this->failWithErrors($data, 'Почта России не вернула заказы в «Новые».');
            }

            $refused = [];
            foreach ($shipments->values() as $position => $shipment) {
                if (in_array((int) $shipment->backlog_id, $returned, true)) {
                    $shipment->update(['state' => PochtaShipment::CREATED, 'batch_name' => null, 'last_error' => null]);
                } else {
                    $refused[$shipment->id] = implode(' ', $this->errorTexts($data, $position)) ?: 'Почта не вернула этот заказ в «Новые».';
                }
            }

            $exists = $this->delivery->client()->request('GET', '/1.0/batch/'.rawurlencode($batch->name));
            if ($exists['status'] === 404 && ! $batch->shipments()->exists()) {
                $batch->delete();
                $batch = null;
            } else {
                $batch = $this->syncBatch($batch);
            }
            // Причину пишем после обновления партии: оно очищает старые ошибки заказов.
            foreach ($refused as $id => $reason) {
                PochtaShipment::query()->whereKey($id)->update(['last_error' => $reason]);
            }
            $batch?->load('shipments');

            return ['batch' => $batch, 'returned' => count($returned), 'errors' => $this->errorTexts($data)];
        } finally {
            $lock->release();
        }
    }

    // ------------------------------------------------------------------ документы

    /** @return array{body: string, content_type: string, filename: string} */
    public function batchF103(PochtaBatch $batch): array
    {
        return $this->file('/1.0/forms/'.rawurlencode($batch->name).'/f103pdf', [], 'application/pdf', 'f103-'.$batch->name.'.pdf');
    }

    /** Архив партии: Ф103, Ф7п/Ф112/Ф22 и таблица заказов. */
    public function batchPackage(PochtaBatch $batch): array
    {
        return $this->file('/1.0/forms/'.rawurlencode($batch->name).'/zip-all', [], 'application/zip', 'pochta-'.$batch->name.'.zip');
    }

    /** Ярлык (Ф7п или Е-1) одного заказа: до формирования партии и после него. */
    public function shipmentForms(PochtaShipment $shipment, ?string $sendingDate = null): array
    {
        if (! $shipment->backlog_id) {
            throw new PochtaShipmentException('У отправления нет номера в Почте.');
        }

        $date = $sendingDate ? Carbon::parse($sendingDate)->toDateString() : ($shipment->batch?->sending_date?->toDateString() ?? now()->toDateString());
        $path = $shipment->isDeletable()
            ? '/1.0/forms/backlog/'.$shipment->backlog_id.'/forms'
            : '/1.0/forms/'.$shipment->backlog_id.'/forms';

        return $this->file($path, ['sending-date' => $date], 'application/pdf', 'pochta-'.$shipment->order_num.'.pdf');
    }

    /** @return array{body: string, content_type: string, filename: string} */
    private function file(string $path, array $query, string $fallbackType, string $filename): array
    {
        $result = $this->delivery->client()->download($path, $query);
        if (! $result['successful'] || $result['body'] === '') {
            $error = (array) ($result['error'] ?? []);
            $code = (string) ($error['sub-code'] ?? $error['code'] ?? '');
            $text = match (true) {
                $result['status'] === 503 => 'Почта России недоступна. Попробуйте позже.',
                $code !== '' && config('pochta_errors.'.$code) !== null => (string) config('pochta_errors.'.$code),
                filled($error['desc'] ?? null) => 'Почта России не выдала документ: '.$error['desc'],
                default => 'Почта России не вернула документ (код '.$result['status'].').',
            };
            throw new PochtaShipmentException($text, $result['status'] >= 500 ? 502 : 422);
        }

        return [
            'body' => $result['body'],
            'content_type' => $result['content_type'] && ! str_contains($result['content_type'], 'json') ? $result['content_type'] : $fallbackType,
            'filename' => preg_replace('/[^\w.\-]+/u', '_', $filename),
        ];
    }

    // ------------------------------------------------------------------ синхронизация и отгрузка

    /** Партии, в которых есть отправления, не принятые в отделении. */
    public function openBatches()
    {
        return PochtaBatch::query()->whereHas('shipments', fn ($query) => $query->where('state', PochtaShipment::IN_BATCH))->get();
    }

    /**
     * Обновляет статус партии. Когда партию приняли в отделении (ACCEPTED/SENT), каждому её заказу присваивается трек
     * и статус «Отгружен».
     */
    public function syncBatch(PochtaBatch $batch): PochtaBatch
    {
        $result = $this->delivery->client()->request('GET', '/1.0/batch/'.rawurlencode($batch->name));
        if (! $result['successful']) {
            $batch->update(['last_error' => $result['status'] === 404 ? 'Партия не найдена в Почте России.' : $this->failureText($result, 'Не удалось получить партию.')]);

            return $batch->refresh();
        }

        $data = (array) $result['data'];
        $batch->update(array_filter([
            'status' => $data['batch-status'] ?? null,
            'shipments_count' => isset($data['shipment-count']) ? (int) $data['shipment-count'] : null,
            'mail_type' => $data['mail-type'] ?? null,
            'mail_category' => $data['mail-category'] ?? null,
        ], fn ($value) => $value !== null) + ['synced_at' => now(), 'last_error' => null]);

        foreach ($batch->shipments()->where('state', PochtaShipment::IN_BATCH)->get() as $shipment) {
            if (! filled($shipment->barcode) && ($info = $this->shipmentInfo((int) $shipment->backlog_id)) && filled($info['barcode'] ?? null)) {
                $shipment->update(['barcode' => (string) $info['barcode'], 'last_error' => null]);
            }
            if ($batch->isHandedOver() && filled($shipment->barcode)) {
                $this->markShipped($shipment);
            }
        }

        return $batch->refresh();
    }

    /** @return int сколько партий обновлено */
    public function syncOpenBatches(): int
    {
        $count = 0;
        foreach ($this->openBatches() as $batch) {
            try {
                $this->syncBatch($batch);
                $count++;
            } catch (Throwable $exception) {
                Log::warning('Pochta: партия не обновлена', ['batch' => $batch->name, 'error' => $exception->getMessage()]);
            }
        }

        return $count;
    }

    // ------------------------------------------------------------------ статусы и трек из кабинета Почты

    /** Сколько дней после приёма партии ждём первую операцию трекинга, прежде чем считать посылку не принятой. */
    private const ACCEPTANCE_DAYS = 2;

    /**
     * Обновляет отправления, которые ещё в движении: до сдачи — каждый запуск, в пути — раз в три часа.
     * Партию чаще всего отправляют в кабинете Почты, поэтому спрашиваем о каждом отправлении, а не только о своих партиях.
     *
     * @return array{checked: int, changed: int}
     */
    public function syncShipments(int $limit = 150, bool $force = false): array
    {
        $result = ['checked' => 0, 'changed' => 0];
        PochtaShipment::query()->active()
            ->whereNull('tracking_finished_at')->whereNotNull('backlog_id')
            ->where('created_at', '>=', now()->subDays(180))
            ->when(! $force, fn ($query) => $query->where(fn ($query) => $query
                ->where('state', '!=', PochtaShipment::SHIPPED)
                ->orWhereNull('tracked_at')
                ->orWhere('tracked_at', '<', now()->subHours(3))))
            ->orderByRaw('tracked_at is not null, tracked_at')
            ->limit($limit)->get()
            ->each(function (PochtaShipment $shipment) use (&$result) {
                try {
                    $before = [$shipment->state, $shipment->post_status, $shipment->barcode];
                    $this->syncShipment($shipment);
                    $result['checked']++;
                    $result['changed'] += $before !== [$shipment->state, $shipment->post_status, $shipment->barcode] ? 1 : 0;
                } catch (Throwable $exception) {
                    Log::warning('Pochta: отправление не обновлено', ['shipment_id' => $shipment->id, 'error' => $exception->getMessage()]);
                }
            });

        return $result;
    }

    /** Состояние одного отправления из Почты: партия, трек, раздел кабинета и последняя операция. */
    public function syncShipment(PochtaShipment $shipment): PochtaShipment
    {
        $client = $this->delivery->client();
        $found = $client->request('GET', '/1.0/shipment/'.$shipment->backlog_id);

        if ($found['status'] === 404) {
            $backlog = $client->request('GET', '/1.0/backlog/'.$shipment->backlog_id);
            if ($backlog['successful']) {
                // В «Новых»: партию не собирали или заказ вернули из неё в кабинете.
                $this->applyPostStatus($shipment, ['status' => 'new', 'operation' => null, 'at' => null, 'finished' => false], [
                    'state' => PochtaShipment::CREATED, 'batch_name' => null,
                    'barcode' => filled($backlog['data']['barcode'] ?? null) ? (string) $backlog['data']['barcode'] : $shipment->barcode,
                ]);
            } elseif ($backlog['status'] === 404 && ($backlog['data']['sub-code'] ?? null) === 'RESOURCE_NOT_FOUND' && $shipment->state !== PochtaShipment::SHIPPED) {
                $shipment->update(['state' => PochtaShipment::DELETED, 'tracked_at' => now(), 'last_error' => 'Удалено в кабинете Почты.']);
                $this->noteOnOrder($shipment, 'Почта России: отправление удалено в кабинете Почты.');
            }

            return $shipment;
        }
        if (! $found['successful'] || ! is_array($found['data']) || $found['data'] === []) {
            throw new PochtaShipmentException($this->failureText($found, 'Почта России не вернула отправление.'), 502);
        }

        $info = $found['data'];
        $changes = filled($info['barcode'] ?? null) ? ['barcode' => (string) $info['barcode']] : [];
        $batch = null;
        if (filled($info['batch-name'] ?? null)) {
            // Партию могли собрать в кабинете: заводим её у себя, чтобы она была и на вкладке «Партии».
            $batch = PochtaBatch::query()->firstOrCreate(['name' => (string) $info['batch-name']], [
                'mail_type' => $info['mail-type'] ?? null, 'mail_category' => $info['mail-category'] ?? null,
                'shipments_count' => 1, 'status' => $info['batch-status'] ?? 'CREATED',
            ]);
            if (filled($info['batch-status'] ?? null) && $batch->status !== $info['batch-status']) {
                $batch->update(['status' => $info['batch-status'], 'synced_at' => now()]);
            }
            $changes['batch_name'] = $batch->name;
            if ($shipment->state === PochtaShipment::CREATED) {
                $changes['state'] = PochtaShipment::IN_BATCH;
            }
        }

        $status = $this->postStatus($info, $shipment);
        $this->applyPostStatus($shipment, $status, $changes);

        if ($batch?->isHandedOver() && $shipment->state === PochtaShipment::IN_BATCH && filled($shipment->barcode)) {
            $this->markShipped($shipment);
            $shipment->refresh()->update(['post_status' => $status['status']]);
        }

        // После «Отгружен»: посылку из кабинета мы могли найти уже вручённой.
        if ($status['status'] === 'delivered') {
            $this->markDelivered($shipment);
        }

        return $shipment;
    }

    /**
     * Посылка точно у получателя. Похожие операции («Получено в почтомате») не принимаем: по «Вручено» отслеживание
     * завершается и закрывается заказ, а посылка ещё лежит в ячейке.
     */
    private function handedToRecipient(array $info): bool
    {
        $operation = trim((string) ($info['human-operation-name'] ?? ''));

        return ($info['last-oper-type'] ?? null) === 'GIVING' || preg_match('/^(получено|вручено)$|адресат/iu', $operation) === 1;
    }

    /** Заказ — «Доставлен», только из «Отгружен»: отменённые, возвращённые и исправленные менеджером не трогаем. */
    private function markDelivered(PochtaShipment $shipment): void
    {
        $order = $shipment->order()->first();
        if ($order?->status !== OrderStatus::SHIPPED) {
            return;
        }
        if (! app(OrderCreationService::class)->updateOrderStatus($order, OrderStatus::DELIVERED)) {
            // Отслеживание уже завершено: открываем его снова, чтобы следующий запуск повторил.
            $shipment->update(['tracking_finished_at' => null]);
        }
    }

    /**
     * Раздел кабинета Почты по данным отправления в партии.
     *
     * @param  array<string, mixed>  $info  ответ GET /1.0/shipment/{id}
     * @return array{status: string, operation: ?string, at: ?string, finished: bool}
     */
    private function postStatus(array $info, PochtaShipment $shipment): array
    {
        $type = (string) ($info['last-oper-type'] ?? '');
        $attribute = (string) ($info['last-oper-attr'] ?? '');
        $operation = trim((string) ($info['human-operation-name'] ?? '')) ?: null;
        $row = fn (string $status, ?string $text, bool $finished = false) => ['status' => $status, 'operation' => $text, 'at' => $info['last-oper-date'] ?? null, 'finished' => $finished];

        // Регистрация номера движением не считается: посылка ещё у нас.
        if (($type !== '' || $operation) && ! in_array($type, ['REGISTERING', 'UNKNOWN'], true)) {
            $received = ($type === 'GIVING' || preg_match('/^(получено|вручен)/iu', (string) $operation)) && $this->handedToRecipient($info);
            if (str_starts_with($attribute, 'GIVING_SENDER') || preg_match('/^(получено|вручен\S*) отправител/iu', (string) $operation)) {
                return $row('returning', $operation ?? 'Вернулось отправителю', true);
            }
            // После «Возврата» идут обычные операции обратной дороги: посылка остаётся возвратом.
            if ($type === 'RETURNING' || ($shipment->post_status === 'returning' && ! preg_match('/адресат/iu', (string) $operation))) {
                return $row('returning', $operation ?? 'Возврат', (bool) $received);
            }

            return $received ? $row('delivered', $operation ?? 'Вручено', true) : $row('in_transit', $operation);
        }

        if (! in_array($info['batch-status'] ?? null, PochtaBatch::HANDED_OVER, true)) {
            return match ($info['customs-declaration']['status'] ?? null) {
                'TRANSIT', 'IN_PROGRESS' => $row('declaring', 'Декларация на рассмотрении'),
                'REJECTED', 'ILLEGAL_DATA', 'FTS_ERROR' => $row('declaring', 'Декларация не прошла: проверьте её в кабинете Почты'),
                default => $row('to_handover', null),
            };
        }

        return $shipment->shipped_at?->lt(now()->subDays(self::ACCEPTANCE_DAYS))
            ? $row('not_accepted', 'Партию приняли, а движения этой посылки нет. Проверьте её в кабинете Почты')
            : $row('in_transit', 'Партия принята в отделении');
    }

    /** @param  array<string, mixed>  $changes */
    private function applyPostStatus(PochtaShipment $shipment, array $status, array $changes = []): void
    {
        $before = $shipment->post_status;
        $shipment->update($changes + [
            'post_status' => $status['status'],
            'post_operation' => $status['operation'] ? mb_substr($status['operation'], 0, 255) : null,
            'post_operation_at' => $status['at'] ? Carbon::parse($status['at'])->setTimezone(config('app.timezone')) : null,
            'tracked_at' => now(),
            'tracking_finished_at' => $status['finished'] ? now() : null,
        ]);

        if ($before !== $shipment->post_status) {
            $this->noteOnOrder($shipment, 'Почта России: «'.$shipment->postStatusLabel().'»'
                .($shipment->post_operation ? ', '.$shipment->post_operation : '')
                .($shipment->barcode ? '. Трек '.$shipment->barcode : '').'.');
        }
    }

    /** Сбой записи в историю не должен останавливать обновление статусов. */
    private function noteOnOrder(PochtaShipment $shipment, string $text): void
    {
        try {
            if ($order = $shipment->order()->first()) {
                app(OrderHistoryService::class)->logNote($order, $text);
            }
        } catch (Throwable $exception) {
            Log::warning('Pochta: статус не записан в историю заказа', ['shipment_id' => $shipment->id, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * Заказы, которые менеджер завёл в кабинете Почты сам, не из админки: ищем по номеру заказа и привязываем, чтобы трек
     * и статус вернулись в заказ. Отправления, оформленные прямо в отделении, в кабинете не видны и не найдутся.
     *
     * @return int сколько привязано
     */
    public function adoptFromCabinet(int $days = 60, int $limit = 60): int
    {
        $orders = Order::query()
            ->whereHas('deliveryMethod', fn ($query) => $query->whereIn('code', PochtaDeliveryService::METHOD_CODES))
            ->where('payment_status', PaymentStatus::PAID->value)
            ->whereIn('status', array_map(fn (OrderStatus $status) => $status->value, [...self::SHIPPABLE_ORDER_STATUSES, OrderStatus::SHIPPED]))
            ->where('created_at', '>=', now()->subDays($days))
            ->whereNotIn('id', PochtaShipment::query()->active()->select('order_id'))
            ->with('deliveryMethod')->orderByDesc('id')->limit($limit)->get();

        $adopted = 0;
        foreach ($orders as $order) {
            try {
                $number = $this->orderNum($order);
                $found = $this->delivery->client()->request('GET', '/1.0/shipment/search', query: ['query' => $number]);
                $same = collect($found['successful'] ? (array) $found['data'] : [])
                    ->filter(fn ($row) => is_array($row) && (string) ($row['order-num'] ?? '') === $number && isset($row['id']) && ! ($row['is-deleted'] ?? false));
                // Двух отправлений с одним номером быть не должно: какое верное, решает менеджер.
                $remote = $same->count() === 1 ? $same->first() : ($same->isEmpty() ? $this->findInBacklog($number) : null);
                if (! $remote) {
                    continue;
                }
                $shipment = $this->store($order, [
                    'order-num' => $number, 'mail-type' => (string) ($remote['mail-type'] ?? ''), 'mail-category' => (string) ($remote['mail-category'] ?? ''),
                    'mass' => (int) ($remote['mass'] ?? 0), 'mail-direct' => (int) ($remote['mail-direct'] ?? config('pochta_countries.RU', 643)),
                ], $remote, null);
                $this->noteOnOrder($shipment, 'Почта России: найдено отправление, созданное в кабинете Почты.');
                $this->syncShipment($shipment);
                $adopted++;
            } catch (Throwable $exception) {
                Log::warning('Pochta: поиск отправления в кабинете не удался', ['order_id' => $order->id, 'error' => $exception->getMessage()]);
            }
        }

        return $adopted;
    }

    /**
     * Партию приняли: трек в заказ и в МойСклад, заказ — «Отгружен». Трек пишется в «Трек-номер Почта России»
     * без полной выгрузки заказа в МойСклад (она вернула бы туда статус сайта и затёрла статус склада): уходят только треки.
     */
    public function markShipped(PochtaShipment $shipment): void
    {
        $order = $shipment->order()->first();
        if (! $order) {
            return;
        }

        $pushTrack = false;
        DB::transaction(function () use ($shipment, $order, &$pushTrack) {
            $shipment->update(['state' => PochtaShipment::SHIPPED, 'shipped_at' => now()]);
            $pushTrack = $this->attachTrack($order, $shipment);
        });

        if ($pushTrack && filled($order->moysklad_order_uuid)) {
            PushOrderTracksToMoySkladJob::dispatch($order->id);
        }

        if (in_array($order->status, self::SHIPPABLE_ORDER_STATUSES, true)) {
            app(OrderCreationService::class)->updateOrderStatus($order, OrderStatus::SHIPPED);
        }
    }

    /** @return bool трек записан в заказ (его нужно передать в МойСклад) */
    private function attachTrack(Order $order, PochtaShipment $shipment): bool
    {
        $meta = is_array($order->legacy_meta) ? $order->legacy_meta : [];
        $current = trim((string) ($meta['russian_post_tracking_number'] ?? $meta['russian_post_track'] ?? ''));

        if ($current === $shipment->barcode) {
            return false;
        }
        if ($current !== '') {
            // Менеджер вписал другой трек: не затираем, но говорим об этом.
            $shipment->update(['last_error' => 'В заказе уже указан другой трек: '.$current.'. Трек Почты — '.$shipment->barcode.'.']);

            return false;
        }

        $meta['russian_post_tracking_number'] = $shipment->barcode;
        // Тихо: правка трека не должна запускать полную выгрузку заказа в МойСклад.
        $order->forceFill(['legacy_meta' => $meta])->saveQuietly();

        return true;
    }

    // ------------------------------------------------------------------ служебное

    private function orderNum(Order $order): string
    {
        return (string) ($order->order_number ?: $order->id);
    }

    private function countryCodeByName(string $name): ?string
    {
        if ($name === '') {
            return null;
        }
        if (preg_match('/^[A-Za-z]{2}$/', $name)) {
            return strtoupper($name);
        }

        return Country::query()->where('name', $name)->value('code') ?: null;
    }

    /**
     * Запрос к API, ответ которого должен быть успешным. Почта может ответить 200 и вернуть `errors`, поэтому
     * успех определяет вызывающий по содержимому ответа.
     *
     * @return array<string, mixed>
     *
     * @throws PochtaShipmentException связь, авторизация или отказ уровня HTTP
     */
    private function call(string $method, string $path, array $payload = [], array $query = []): array
    {
        $result = $this->delivery->client()->request($method, $path, $payload, $query);
        if (! $result['successful']) {
            throw new PochtaShipmentException($this->failureText($result, 'Почта России не выполнила запрос.'), $result['status'] >= 500 ? 502 : 422);
        }

        return (array) $result['data'];
    }

    /** @param array{status: int, data: mixed} $result */
    private function failureText(array $result, string $fallback): string
    {
        $status = (int) $result['status'];
        $data = (array) $result['data'];

        if ($status === 503) {
            return 'Почта России недоступна или интеграция не настроена. Попробуйте позже.';
        }
        if (in_array($status, [401, 403], true)) {
            return 'Почта России не приняла доступ интеграции (токен или логин). Проверьте настройки.';
        }

        $messages = $this->errorTexts($data);
        $own = $data['desc'] ?? $data['message'] ?? $data['error-description'] ?? null;

        return $messages ? implode(' ', $messages) : ($own ? $fallback.' '.$own : $fallback);
    }

    /** @param array<string, mixed> $data */
    private function failWithErrors(array $data, string $fallback): never
    {
        $messages = $this->errorTexts($data);

        throw new PochtaShipmentException($messages ? implode(' ', $messages) : $fallback, 422, $messages);
    }

    /** Ответ с одним кодом ошибки (смена даты, электронная Ф103): `error-code` не пустой и не «UNDEFINED». */
    private function failIfErrorCode(array $data, string $fallback): void
    {
        $code = $data['error-code'] ?? null;
        if (filled($code) && $code !== 'UNDEFINED') {
            throw new PochtaShipmentException($this->codeText((string) $code, null, $data['error-details'] ?? null) ?: $fallback);
        }
    }

    /**
     * Тексты ошибок из ответа API. Форматы разных методов: `errors[].error-codes[]{code,description,details}`
     * (создание заказа) и `errors[]{error-code,error-description,error-details}` (партии, удаление).
     *
     * @param  array<string, mixed>  $data
     * @param  ?int  $position  только ошибки заказа с этим индексом в отправленном списке
     * @return array<int, string>
     */
    private function errorTexts(array $data, ?int $position = null): array
    {
        $texts = [];
        foreach ((array) ($data['errors'] ?? []) as $error) {
            if (! is_array($error) || ($position !== null && (int) ($error['position'] ?? -1) !== $position)) {
                continue;
            }
            foreach ((array) ($error['error-codes'] ?? []) as $code) {
                $texts[] = $this->codeText((string) ($code['code'] ?? ''), $code['description'] ?? null, $code['details'] ?? null);
            }
            if (isset($error['error-code'])) {
                $texts[] = $this->codeText((string) $error['error-code'], $error['error-description'] ?? null, $error['error-details'] ?? null);
            }
        }

        return array_values(array_unique(array_filter($texts)));
    }

    private function codeText(string $code, ?string $description, ?string $details): string
    {
        $text = trim((string) (config('pochta_errors.'.$code) ?: $description ?: $code));
        $details = trim((string) $details);

        return $details !== '' && $details !== $text ? $text.' ('.$details.')' : $text;
    }
}
