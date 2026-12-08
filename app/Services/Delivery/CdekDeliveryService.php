<?php

namespace App\Services\Delivery;

use App\Models\CdekOrder;
use App\Models\CdekStatusEvent;
use App\Models\DeliveryServiceSetting;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\ShipmentStatus;
use App\Services\Delivery\Cdek\CdekClient;
use App\Services\Delivery\Cdek\CdekParcel;
use App\Services\Delivery\Cdek\CdekStatus;
use App\Services\Notifications\CdekDeliveryNotificationService;
use App\Services\Order\OrderCreationService;
use App\Services\Order\OrderHistoryService;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

class CdekDeliveryService extends DeliveryService
{
    private CdekClient $client;

    public function __construct(array $methodSettings = [], private ?CdekDeliveryNotificationService $notificationService = null)
    {
        $database = $this->withoutEmptyOverrides(
            DeliveryServiceSetting::query()->where('service_name', 'cdek')->value('settings') ?? [],
        );
        $this->settings = array_replace_recursive(config('services.cdek_delivery'), $database, $methodSettings);
        $this->notificationService ??= app(CdekDeliveryNotificationService::class);
        $this->client = new CdekClient($this->settings);
    }

    public function cities(string $query, string $countryCode = 'RU'): array
    {
        $result = $this->client->request('GET', '/v2/location/suggest/cities', query: [
            'name' => $query, 'country_code' => strtoupper($countryCode),
        ]);
        return $result['successful'] ? ($result['data'] ?? []) : [];
    }

    public function pickupPoints(array $filter = []): array
    {
        $query = array_filter([
            'code' => $filter['code'] ?? null,
            'city_code' => $filter['city_code'] ?? null,
            'region_code' => $filter['region_code'] ?? null,
            'country_code' => isset($filter['country_code']) ? strtoupper($filter['country_code']) : 'RU',
            'type' => $filter['type'] ?? 'ALL',
            'is_handout' => $filter['is_handout'] ?? true,
        ], fn ($value) => $value !== null && $value !== '');
        $result = $this->client->request('GET', '/v2/deliverypoints', query: $query);
        $points = $result['successful'] ? ($result['data'] ?? []) : [];
        // For COD only points that can accept cashless payment are meaningful.
        // If CDEK does not return this capability, keep the point visible so a
        // provider-side change cannot empty checkout completely.
        if (! empty($this->settings['cod_pickup_only'])) {
            $points = array_values(array_filter($points, fn (array $point) => ! array_key_exists('have_cashless', $point) || (bool) $point['have_cashless']));
        }
        return $points;
    }

    /** Nearest regional points when the selected settlement has none of its own. */
    public function nearbyPickupPoints(int $cityCode, string $type = 'ALL'): array
    {
        return Cache::remember("cdek:nearby-points:{$cityCode}:{$type}", now()->addDay(), function () use ($cityCode, $type) {
            $cityResult = $this->client->request('GET', '/v2/location/cities', query: ['code' => $cityCode]);
            $cities = $cityResult['successful'] ? ($cityResult['data'] ?? []) : [];
            $city = is_array($cities) && array_is_list($cities) ? ($cities[0] ?? null) : $cities;
            $regionCode = data_get($city, 'region_code');
            $latitude = data_get($city, 'latitude');
            $longitude = data_get($city, 'longitude');

            if (! $regionCode || ! is_numeric($latitude) || ! is_numeric($longitude)) return [];

            return collect($this->pickupPoints(['region_code' => (int) $regionCode, 'type' => $type]))
                ->map(function (array $point) use ($latitude, $longitude) {
                    $pointLatitude = data_get($point, 'location.latitude');
                    $pointLongitude = data_get($point, 'location.longitude');
                    if (is_numeric($pointLatitude) && is_numeric($pointLongitude)) {
                        $point['distance_km'] = $this->distanceKm((float) $latitude, (float) $longitude, (float) $pointLatitude, (float) $pointLongitude);
                    }
                    return $point;
                })
                ->filter(fn (array $point) => isset($point['distance_km']))
                ->sortBy('distance_km')
                ->values()
                ->all();
        });
    }

    private function distanceKm(float $fromLatitude, float $fromLongitude, float $toLatitude, float $toLongitude): float
    {
        $latitudeDelta = deg2rad($toLatitude - $fromLatitude);
        $longitudeDelta = deg2rad($toLongitude - $fromLongitude);
        $value = sin($latitudeDelta / 2) ** 2
            + cos(deg2rad($fromLatitude)) * cos(deg2rad($toLatitude)) * sin($longitudeDelta / 2) ** 2;

        return 6371 * 2 * atan2(sqrt($value), sqrt(1 - $value));
    }

    /**
     * All RU reception points for the admin "sender city" picker: the manager
     * picks an office/warehouse that accepts parcels and the city code comes
     * straight from CDEK. The full
     * list is cached for a day (CDEK allows pickup-point data up to a day old);
     * a failed request is not cached. Search ranks city prefix > city contains
     * > region > address and returns at most $limit items.
     */
    public function warehouses(string $query = '', int $limit = 100): array
    {
        $points = Cache::get('cdek:sender-offices:ru');
        if ($points === null) {
            $result = $this->client->request('GET', '/v2/deliverypoints', query: ['country_code' => 'RU', 'is_reception' => true]);
            if (! $result['successful']) return [];

            $points = collect($result['data'] ?? [])
                ->map(fn (array $point) => [
                    'code' => (string) ($point['code'] ?? ''),
                    'type' => $point['type'] ?? null,
                    'city' => (string) data_get($point, 'location.city', ''),
                    'city_code' => (int) data_get($point, 'location.city_code'),
                    'region' => (string) data_get($point, 'location.region', ''),
                    'address' => (string) (data_get($point, 'location.address') ?: data_get($point, 'location.address_full', '')),
                    'postal_code' => (string) data_get($point, 'location.postal_code', ''),
                ])
                ->filter(fn (array $point) => $point['city_code'] > 0 && $point['city'] !== '')
                ->sortBy([['city', 'asc'], ['address', 'asc']], SORT_STRING)
                ->values()
                ->all();
            Cache::put('cdek:sender-offices:ru', $points, now()->addDay());
        }

        $query = trim($query);
        if ($query === '') return array_slice($points, 0, $limit);

        // A manager often pastes a complete address ("Петергоф,
        // Астрономическая улица, 8к2"), whereas CDEK returns city and
        // address separately and abbreviates street types. Compare normalized
        // words across all fields so this remains searchable.
        $needle = $this->warehouseSearchWords($query);
        $matched = [];
        foreach ($points as $point) {
            $city = $this->warehouseSearchText($point['city']);
            $region = $this->warehouseSearchText($point['region']);
            $address = $this->warehouseSearchText($point['address']);
            $haystack = trim("{$city} {$region} {$address}");
            $matchesAllWords = $needle !== [] && collect($needle)
                ->every(fn (string $word) => str_contains($haystack, $word));

            $score = match (true) {
                str_starts_with($city, implode(' ', $needle)) => 0,
                str_contains($city, implode(' ', $needle)) => 1,
                str_contains($region, implode(' ', $needle)) => 2,
                str_contains($address, implode(' ', $needle)) => 3,
                $matchesAllWords => 4,
                default => null,
            };
            if ($score !== null) $matched[] = ['score' => $score, 'point' => $point];
        }

        usort($matched, fn (array $a, array $b) => [$a['score'], $a['point']['city'], $a['point']['address']]
            <=> [$b['score'], $b['point']['city'], $b['point']['address']]);

        return array_slice(array_column($matched, 'point'), 0, $limit);
    }

    /** @return array<int, string> */
    private function warehouseSearchWords(string $value): array
    {
        // CDEK can omit the street type entirely ("Астрономическая" instead
        // of "Астрономическая ул."), so it must not make an otherwise exact
        // city-and-street query fail.
        $optionalStreetWords = ['ул', 'пр', 'кт', 'б', 'р', 'пер', 'д', 'ш'];

        return array_values(array_filter(
            explode(' ', $this->warehouseSearchText($value)),
            fn (string $word) => $word !== '' && ! in_array($word, $optionalStreetWords, true),
        ));
    }

    private function warehouseSearchText(string $value): string
    {
        $value = strtr(mb_strtolower($value), [
            'ё' => 'е',
            'проспект' => 'пр-кт', 'улица' => 'ул', 'бульвар' => 'б-р',
            'переулок' => 'пер', 'проезд' => 'пр-д', 'шоссе' => 'ш',
        ]);

        // Make "8к2" and CDEK's "8, к. 2" equivalent before tokenizing.
        $value = preg_replace('/(?<=\p{L})(?=\d)|(?<=\d)(?=\p{L})/u', ' ', $value) ?? $value;
        $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? $value;

        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    /** Tariffs available under the connected CDEK contract for the admin setup form. */
    public function availableTariffs(): array
    {
        $result = $this->client->request('GET', '/v2/calculator/alltariffs');
        if (! $result['successful']) return [];

        $tariffs = $result['data']['tariff_codes'] ?? $result['data'] ?? [];

        return collect($tariffs)
            ->flatMap(function (array $tariff) {
                // Current CDEK API response groups codes by tariff name and
                // puts individual variants in delivery_modes. Keep support
                // for the earlier flat shape too.
                $modes = isset($tariff['tariff_code']) ? [$tariff] : ($tariff['delivery_modes'] ?? []);

                return collect($modes)->map(fn (array $mode) => [
                    'code' => (int) ($mode['tariff_code'] ?? 0),
                    'name' => trim(implode(' ', array_filter([
                        $tariff['tariff_name'] ?? null,
                        $mode['delivery_mode_name'] ?? $tariff['delivery_mode_name'] ?? null,
                    ]))),
                ]);
            })
            ->filter(fn (array $tariff) => $tariff['code'] > 0 && $tariff['name'] !== '')
            ->sortBy('name')->values()->all();
    }

    public function calculateTariffs(string $deliveryType, array $destination, array $items, ?string $pickupPoint = null): array
    {
        $this->assertSenderConfigured();
        $isPickup = in_array($deliveryType, ['pickup', 'postamat'], true);
        if ($isPickup && ! $pickupPoint) throw new InvalidArgumentException($deliveryType === 'postamat' ? 'Выберите постамат СДЭК.' : 'Выберите пункт выдачи СДЭК.');
        if ($deliveryType === 'courier' && (! filled($destination['city_code'] ?? null) || ! filled($destination['address'] ?? null))) {
            throw new InvalidArgumentException('Для курьерской доставки укажите город СДЭК и адрес.');
        }

        $package = $this->package($items, 'quote');
        // Постамат принимает посылку только по размеру ячеек: проверяем сразу при
        // выборе, а не после оплаты, когда СДЭК отклоняет заявку.
        $this->assertParcelFits($deliveryType, $pickupPoint, $package);

        $payload = [
            'type' => (int) ($this->settings['order_type'] ?? 1),
            'currency' => 643,
            'lang' => 'rus',
            'from_location' => $this->senderLocation(),
            'to_location' => $deliveryType === 'courier' ? [
                'code' => (int) $destination['city_code'],
                'address' => $destination['address'],
            ] : ['code' => (int) ($destination['city_code'] ?? 0)],
            'packages' => [$package],
        ];
        if ($isPickup) $payload['delivery_point'] = $pickupPoint;

        $result = $this->client->request('POST', '/v2/calculator/tarifflist', $payload);
        if (! $result['successful']) return [];

        // CDEK calls modes 1/2 "from door" and 3/4 "from warehouse".
        // The selected tariffs are frequently the warehouse variants (136,
        // 137 and 368), so filtering only by 1/2 made valid tariffs vanish
        // from checkout.
        $deliveryModes = $this->deliveryModes($deliveryType);
        // The configured codes are default checkout tariffs, one for each
        // destination type: 137 courier, 136 pickup point, 368 postamat.
        $allowedCodes = array_map('intval', $this->settings['tariff_codes'] ?? []);
        // За пределами РФ (Беларусь, Казахстан…) СДЭК отдаёт международные
        // экспресс-тарифы: 482 — склад-дверь, 483 — склад-склад. Без них список
        // фильтровался в ноль, заказ уходил без тарифа и доставки.
        if ($allowedCodes !== []) {
            $allowedCodes = array_values(array_unique(array_merge($allowedCodes, [482, 483])));
        }
        $daysOffset = max(0, (int) ($this->settings['delivery_days_offset'] ?? 0));
        return collect($result['data']['tariff_codes'] ?? [])
            ->filter(fn (array $tariff) => in_array((int) ($tariff['delivery_mode'] ?? 0), $deliveryModes, true))
            ->filter(fn (array $tariff) => $allowedCodes === [] || in_array((int) ($tariff['tariff_code'] ?? 0), $allowedCodes, true))
            ->map(fn (array $tariff) => $this->presentTariff($tariff, $deliveryType, $daysOffset))
            ->values()->all();
    }

    /**
     * Дополняет данные доставки СДЭК, пришедшие без тарифа (например, из ручного
     * заказа в админке): считает тариф на сервере. Без этого цена доставки
     * оказывалась нулевой и заказ получал бесплатную доставку, хотя правило
     * бесплатной доставки не срабатывало.
     *
     * Заказ не блокируем: если рассчитать не удалось, данные возвращаются как
     * есть, а причина пишется в лог.
     *
     * @param  array<int, array>  $items  проверенные позиции заказа (validated_items)
     */
    public function completeDelivery(array $delivery, array $items): array
    {
        if (filled($delivery['tariff_code'] ?? null) && isset($delivery['price'])) {
            return $delivery;
        }

        try {
            $type = (string) ($delivery['delivery_type'] ?? '');
            if (! in_array($type, ['courier', 'pickup', 'postamat'], true)) {
                return $delivery;
            }

            $destination = is_array($delivery['destination'] ?? null) ? $delivery['destination'] : [];
            $pickupCode = $delivery['pvz']['code'] ?? null;

            // Город пункта выдачи берём у СДЭК по коду пункта: из админки он не приходит.
            if ($type !== 'courier' && ! filled($destination['city_code'] ?? null) && $pickupCode) {
                $cityCode = data_get($this->pickupPoints(['code' => $pickupCode, 'type' => 'ALL']), '0.location.city_code');
                if ($cityCode) {
                    $destination['city_code'] = (int) $cityCode;
                }
            }

            $tariffs = collect($this->calculateTariffs(
                $type,
                $destination,
                array_map(fn (array $item) => $this->checkoutItem($item), $items),
                $pickupCode,
            ));

            // Выбранный менеджером тариф сохраняем, иначе берём самый дешёвый из разрешённых.
            $wanted = (int) ($delivery['tariff_code'] ?? 0);
            $tariff = ($wanted ? $tariffs->firstWhere('tariff_code', $wanted) : null)
                ?? $tariffs->sortBy('price')->first();

            if (! $tariff) {
                Log::warning('CDEK: tariff was not calculated for an order without tariff', [
                    'delivery_type' => $type,
                    'pickup_code' => $pickupCode,
                    'city_code' => $destination['city_code'] ?? null,
                ]);

                return $delivery;
            }

            return array_filter([
                ...$delivery,
                ...$tariff,
                'provider' => 'cdek',
                'delivery_type' => $type,
                'destination' => $destination ?: null,
            ], fn ($value) => $value !== null);
        } catch (\Throwable $exception) {
            Log::warning('CDEK: failed to complete delivery data', ['error' => $exception->getMessage()]);

            return $delivery;
        }
    }

    /**
     * Код города СДЭК по названию города из адреса заказа.
     *
     * В адресе город хранится как «Москва, Россия», «Астана» или «г Рязань, Рязанская обл.».
     * Точное совпадение с подписью из справочника СДЭК берём всегда; для названия без
     * региона — первый результат СДЭК; неоднозначное совпадение не угадываем (null).
     */
    public function resolveCityCode(?string $city, ?string $country = null): ?int
    {
        $city = trim((string) $city);
        $countryCode = $this->countryCodeFor($country);
        if ($city === '' || ! $countryCode) {
            return null;
        }

        $name = trim(explode(',', $city)[0]);
        // «Алматы (Алма-Ата)»: уточнение в скобках не входит в название города у СДЭК, и поиск по всей строке
        // ничего не находил (заказ 42461 остался без города и тарифа).
        $name = trim(preg_replace('/\s*\([^)]*\)/u', '', $name));
        $name = trim(preg_replace('/^(г|гор|п|пгт|пос|с|д|рп|ст-ца)\.?\s+/iu', '', $name));
        if ($name === '') {
            return null;
        }

        try {
            $found = $this->cities($name, $countryCode);
        } catch (\Throwable $exception) {
            Log::warning('CDEK: city lookup failed', ['city' => $city, 'error' => $exception->getMessage()]);

            return null;
        }

        $label = fn (array $item): string => mb_strtolower(trim(implode(', ', array_slice(
            array_map('trim', explode(',', (string) ($item['full_name'] ?? ''))),
            0,
            -1
        ))));
        $wanted = mb_strtolower($city);

        // Витрина хранит город с конечной страной («Москва, Россия»), админка — без неё.
        foreach ($found as $item) {
            $full = mb_strtolower(trim((string) ($item['full_name'] ?? '')));
            if (($label($item) === $wanted || $full === $wanted) && (int) ($item['code'] ?? 0) > 0) {
                return (int) $item['code'];
            }
        }

        if (! str_contains($city, ',')) {
            $same = array_values(array_filter($found, fn (array $item) => (int) ($item['code'] ?? 0) > 0
                && mb_strtolower(trim(explode(',', (string) ($item['full_name'] ?? ''))[0])) === mb_strtolower($name)));
            if ($same !== []) {
                return (int) $same[0]['code'];
            }
        }

        return null;
    }

    private function countryCodeFor(?string $country): ?string
    {
        $country = trim((string) $country);
        if ($country === '') {
            return 'RU';
        }
        if (preg_match('/^[A-Za-z]{2}$/', $country)) {
            return strtoupper($country);
        }

        $code = \App\Models\Country::query()->where('name', $country)->value('code');

        return $code ? strtoupper((string) $code) : null;
    }

    /**
     * Данные курьерской доставки СДЭК из адреса заказа (код города + тариф).
     *
     * Если город не удалось определить однозначно, данные возвращаются без изменений.
     * Тариф сохраняется, только если город не поменялся; иначе считается заново
     * (дешёвый из разрешённых), потому что тариф привязан к городу.
     *
     * @param array $items позиции в формате checkout (model/name/final_price/quantity)
     */
    public function completeCourierFromAddress(array $delivery, array $address, array $items): array
    {
        $street = trim((string) ($address['address'] ?? ''));
        $cityCode = $this->resolveCityCode($address['city'] ?? null, $address['country'] ?? null);
        if (! $cityCode || $street === '') {
            return $delivery;
        }

        $sameCity = (int) data_get($delivery, 'destination.city_code') === $cityCode;
        if (! $sameCity) {
            unset($delivery['tariff_code'], $delivery['tariff_name'], $delivery['delivery_mode'], $delivery['price'], $delivery['period']);
        }

        $delivery = [
            ...$delivery,
            'provider' => 'cdek',
            'delivery_type' => 'courier',
            'destination' => ['city_code' => $cityCode, 'address' => $street],
        ];

        return $this->completeDelivery($delivery, $items);
    }

    /**
     * Recalculate the client-selected option with product data from the server
     * so delivery cost and the pickup point cannot be forged at checkout.
     */
    public function revalidateCheckout(array $delivery, array $items): array
    {
        $deliveryType = (string) ($delivery['delivery_type'] ?? '');
        $destination = $delivery['destination'] ?? [];
        $pickupCode = $delivery['pvz']['code'] ?? null;
        $tariffCode = (int) ($delivery['tariff_code'] ?? 0);

        if (! in_array($deliveryType, ['courier', 'pickup', 'postamat'], true) || ! is_array($destination) || $tariffCode < 1) {
            throw new InvalidArgumentException('Выберите актуальный тариф СДЭК.');
        }

        if (in_array($deliveryType, ['pickup', 'postamat'], true)) {
            $point = collect($this->pickupPoints([
                'city_code' => $destination['city_code'] ?? null,
                'type' => 'ALL',
            ]))->firstWhere('code', $pickupCode);

            if (! $point) {
                throw new InvalidArgumentException('Выбранный пункт выдачи СДЭК недоступен.');
            }
        }

        $tariff = collect($this->calculateTariffs(
            $deliveryType,
            $destination,
            array_map(fn (array $item) => $this->checkoutItem($item), $items),
            $pickupCode,
        ))->firstWhere('tariff_code', $tariffCode);

        if (! $tariff) {
            throw new InvalidArgumentException('Выбранный тариф СДЭК больше недоступен. Выберите другой тариф.');
        }

        return array_filter([
            'provider' => 'cdek',
            'delivery_type' => $deliveryType,
            ...$tariff,
            'destination' => $destination,
            'pvz' => in_array($deliveryType, ['pickup', 'postamat'], true) ? [
                'code' => $point['code'],
                'type' => $point['type'] ?? null,
                'address' => data_get($point, 'location.address') ?? data_get($point, 'location.address_full'),
                'coordinates' => [data_get($point, 'location.longitude'), data_get($point, 'location.latitude')],
            ] : null,
        ], fn ($value) => $value !== null);
    }

    /**
     * Причина, по которой заявку СДЭК ещё нельзя создать, или null.
     *
     * Проверяется дважды: в админском эндпоинте (менеджер сразу видит текст)
     * и перед отправкой в СДЭК. Legacy-заказы приходят с пустым
     * `delivery_data`, и без этой проверки job молча падал в очереди —
     * в интерфейсе после нажатия кнопки не появлялось ничего.
     */
    /**
     * Заказы, оформленные вручную в админке или импортированные, приходят без тарифа.
     * Для ПВЗ и постамата подставляем стандартный тариф «склад-склад» / «склад-постамат»,
     * для курьера считаем город и тариф по адресу заказа.
     */
    public function applyDefaultTariff(Order $order): void
    {
        $delivery = is_array($order->delivery_data) ? $order->delivery_data : [];
        if (($delivery['tariff_code'] ?? null) || ($delivery['provider'] ?? 'cdek') !== 'cdek') return;

        if ($order->loadMissing('deliveryMethod')->deliveryMethod?->code === 'cdek_courier') {
            $this->completeCourierFromOrder($order, $delivery);

            return;
        }

        $type = $delivery['delivery_type'] ?? null;
        if (! in_array($type, ['pickup', 'postamat'], true) || ! ($delivery['pvz']['code'] ?? $delivery['pvz_code'] ?? null)) return;

        $delivery['tariff_code'] = $type === 'postamat' ? 368 : 136;
        $delivery['tariff_name'] ??= $type === 'postamat' ? 'Посылка склад-постамат' : 'Посылка склад-склад';
        $order->forceFill(['delivery_data' => $delivery])->save();
    }

    /**
     * Позиции заказа для расчёта тарифа (в формате checkout). Подарки в расчёт не входят.
     *
     * @return array<int, array>
     */
    public function courierQuoteItems(Order $order): array
    {
        return $order->items()->with('product', 'variant')->get()
            ->reject(fn ($item) => $item->is_gift)
            ->map(fn ($item) => [
                'model' => $item->variant ?? $item->product,
                'name' => $item->product?->name ?? $item->legacy_name ?? 'Товар',
                'final_price' => (float) $item->price,
                'quantity' => (int) $item->quantity,
            ])->values()->all();
    }

    /**
     * Курьерский заказ без тарифа: считаем город и тариф по адресу в момент отправки, чтобы менеджеру
     * не нужно было заново сохранять адрес (заказ 42461). Стоимость доставки заказа не меняется,
     * в МойСклад ничего не уходит.
     */
    private function completeCourierFromOrder(Order $order, array $delivery): void
    {
        $address = $order->loadMissing('address')->address;
        // Без города или улицы считать нечего: причину покажет courierTariffError, лишних запросов к СДЭК нет.
        if (! $address || blank($address->city) || blank($address->address)) {
            return;
        }

        $completed = $this->completeCourierFromAddress(
            $delivery,
            $address->only(['city', 'country', 'address']),
            $this->courierQuoteItems($order),
        );
        if (filled($completed['tariff_code'] ?? null)) {
            $order->forceFill(['delivery_data' => $completed])->save();
        }
    }

    /** Почему у курьерского заказа нет тарифа — понятными словами и с подсказкой, что поправить. */
    public function courierTariffError(Order $order): string
    {
        $address = $order->loadMissing('address')->address;
        $city = trim((string) $address?->city);
        $country = trim((string) $address?->country);
        $countryName = preg_match('/^[A-Za-z]{2}$/', $country)
            ? (\App\Models\Country::query()->where('code', strtoupper($country))->value('name') ?? $country)
            : ($country ?: 'Россия');
        $fix = ' Откройте заказ, «Доставка» → «Изменить», исправьте адрес и сохраните.';

        if ($city === '') {
            return 'Тариф СДЭК не посчитан: в адресе доставки не указан город.'.$fix;
        }
        if (trim((string) $address?->address) === '') {
            return 'Тариф СДЭК не посчитан: в адресе доставки не указаны улица и дом.'.$fix;
        }
        if (! $this->resolveCityCode($city, $country)) {
            return "СДЭК не нашёл город «{$city}» (страна: {$countryName}).".' Откройте заказ, «Доставка» → «Изменить», выберите город из подсказки при вводе и сохраните.';
        }

        return "СДЭК не вернул тариф для адреса в городе «{$city}». Проверьте адрес и повторите; если ошибка останется, проверьте тарифы в настройках СДЭК.";
    }

    /**
     * Предупреждение менеджеру после создания или сохранения курьерского заказа: заявку СДЭК сейчас
     * не создать или в ней остался прежний город. Раньше сохранение проходило «успешно», а причина
     * всплывала только при отправке. null — всё в порядке.
     *
     * @param  array{country?: ?string, city?: ?string}|null  $addressBefore  адрес до сохранения (null — новый заказ)
     */
    public function courierWarning(Order $order, ?array $addressBefore = null): ?string
    {
        $order->loadMissing(['deliveryMethod', 'address', 'cdekOrder']);
        $open = [\App\Enums\OrderStatus::NEW, \App\Enums\OrderStatus::APPROVED, \App\Enums\OrderStatus::PROCESSING];
        if ($order->deliveryMethod?->code !== 'cdek_courier'
            || ! in_array($order->status, $open, true)
            || filled($order->cdekOrder?->cdek_uuid)) {
            return null;
        }

        $delivery = is_array($order->delivery_data) ? $order->delivery_data : [];
        if (blank($delivery['tariff_code'] ?? null) || ($delivery['provider'] ?? 'cdek') !== 'cdek') {
            return $this->courierTariffError($order);
        }

        $address = $order->address;
        if ($addressBefore !== null
            && [$addressBefore['country'] ?? null, $addressBefore['city'] ?? null] !== [$address?->country, $address?->city]
            && ! $this->resolveCityCode($address?->city, $address?->country)) {
            return "СДЭК не нашёл город «{$address?->city}»: в данных доставки остался прежний город. Выберите город из подсказки при вводе и сохраните ещё раз.";
        }

        return null;
    }

    public function readinessError(Order $order): ?string
    {
        $sender = $this->settings['sender'] ?? [];
        if (! filled($sender['city_code'] ?? null) || ! filled($sender['address'] ?? null)) {
            return 'Заполните CDEK_DELIVERY_SENDER_CITY_CODE и CDEK_DELIVERY_SENDER_ADDRESS.';
        }

        $delivery = $order->delivery_data ?? [];
        if (($delivery['provider'] ?? null) === 'pochta') {
            return 'В заказе данные доставки Почты России. Выберите способ доставки СДЭК и пункт выдачи или адрес, затем сохраните.';
        }
        $methodCode = (string) $order->loadMissing('deliveryMethod')->deliveryMethod?->code;
        if (in_array($methodCode, ['cdek_pickup', 'cdek_postamat'], true) && ! ($delivery['pvz']['code'] ?? $delivery['pvz_code'] ?? null)) {
            return 'В заказе не выбран пункт выдачи СДЭК. Откройте блок «Доставка», нажмите «Редактировать» → «Выбрать на карте», выберите пункт и сохраните.';
        }
        if (! ($delivery['tariff_code'] ?? null)) {
            return $methodCode === 'cdek_courier'
                ? $this->courierTariffError($order)
                : 'В заказе нет данных доставки СДЭК: не выбран тариф. Выберите способ доставки СДЭК в заказе и повторите отправку.';
        }

        $address = $order->loadMissing('address')->address;
        $phone = $address?->recipient_phone ?? $order->client?->phone;
        if (! filled($phone)) {
            return 'Для оформления СДЭК нужен телефон получателя.';
        }
        if (! Phone::isValid($phone)) {
            return 'Телефон получателя указан неверно: «'.$phone.'». СДЭК отклонит такую заявку. Исправьте телефон в заказе (формат +7 XXX XXX-XX-XX) и повторите отправку.';
        }

        if (in_array($delivery['delivery_type'] ?? null, ['pickup', 'postamat'], true)) {
            if (! ($delivery['pvz']['code'] ?? $delivery['pvz_code'] ?? null)) {
                return 'Не выбран ПВЗ СДЭК.';
            }
        } elseif ((int) ($delivery['destination']['city_code'] ?? 0) < 1) {
            return 'Для курьерской доставки СДЭК не хватает города получателя: выберите город и адрес СДЭК в заказе.';
        }

        return null;
    }

    /** Причина, по которой посылка заказа не поместится в выбранный постамат, или null. */
    public function parcelFitError(Order $order): ?string
    {
        $delivery = $order->delivery_data ?? [];

        try {
            $this->assertParcelFits(
                (string) ($delivery['delivery_type'] ?? ''),
                $delivery['pvz']['code'] ?? $delivery['pvz_code'] ?? null,
                $this->package($this->orderItems($order), 'check'),
            );
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage();
        }

        return null;
    }

    public function createExternalOrder(Order $order, CdekOrder $cdekOrder): array
    {
        $this->applyDefaultTariff($order);
        if ($error = $this->readinessError($order)) throw new InvalidArgumentException($error);

        $delivery = $order->delivery_data ?? [];
        $tariff = $delivery['tariff_code'];
        $address = $order->loadMissing('address')->address;
        $recipientName = trim(implode(' ', array_filter([$address?->recipient_last_name, $address?->recipient_first_name, $address?->recipient_middle_name]))) ?: 'Покупатель';
        $recipientPhone = Phone::e164($address?->recipient_phone ?? $order->client?->phone);
        $destination = $delivery['destination'] ?? [];
        $isPickup = in_array($delivery['delivery_type'] ?? null, ['pickup', 'postamat'], true);
        $items = $this->orderItems($order);
        $package = $this->package($items, $cdekOrder->external_order_number);
        // Не отправляем заведомо отклоняемую заявку: причина сразу видна менеджеру.
        $this->assertParcelFits((string) ($delivery['delivery_type'] ?? ''), $delivery['pvz']['code'] ?? $delivery['pvz_code'] ?? null, $package);
        $payload = [
            'type' => (int) ($this->settings['order_type'] ?? 1),
            'number' => $cdekOrder->external_order_number,
            'tariff_code' => (int) $tariff,
            'recipient' => ['name' => $recipientName, 'phones' => [['number' => $recipientPhone]]],
            'from_location' => $this->senderLocation(),
            'packages' => [$package],
        ];
        if (filled(data_get($this->settings, 'sender.name'))) {
            $payload['sender'] = array_filter([
                'name' => data_get($this->settings, 'sender.name'),
                'phones' => filled(data_get($this->settings, 'sender.phone')) ? [['number' => data_get($this->settings, 'sender.phone')]] : null,
            ]);
        }
        $payload = array_replace($payload, $this->orderPriceModifiers($items));
        $services = $this->additionalServices();
        if ($services !== []) $payload['services'] = $services;
        if ($isPickup) $payload['delivery_point'] = $delivery['pvz']['code'] ?? $delivery['pvz_code'] ?? null;
        else $payload['to_location'] = ['code' => (int) ($destination['city_code'] ?? 0), 'address' => $destination['address'] ?? $address?->address];

        return $this->client->request('POST', '/v2/orders', $payload, cdekOrderId: $cdekOrder->id);
    }

    public function sync(CdekOrder $cdekOrder): void
    {
        $result = $this->client->request('GET', '/v2/orders', query: ['im_number' => $cdekOrder->external_order_number], cdekOrderId: $cdekOrder->id);
        if (! $result['successful']) return;
        $order = $result['data']['entity'] ?? $result['data'];
        if (! is_array($order) || empty($order['uuid'])) return;

        $latest = collect($order['statuses'] ?? [])->reject(fn (array $status) => $status['deleted'] ?? false)->sortByDesc('date_time')->first() ?? [];
        $statusCode = (string) ($latest['code'] ?? 'CREATED');
        $previousStatus = $cdekOrder->status_code;
        $wasRejected = $cdekOrder->creation_state === 'INVALID';
        $previousError = $cdekOrder->last_error;
        $tracking = ! empty($order['cdek_number']) ? 'https://www.cdek.ru/ru/tracking?order_id='.$order['cdek_number'] : null;
        $creation = $this->creationOutcome($result['data'], $order, $latest, $statusCode, $cdekOrder);

        if (! CdekStatus::isKnown($statusCode)) {
            Log::warning('CDEK: unknown order status code, order status is left unchanged', [
                'order_id' => $cdekOrder->order_id, 'cdek_order_id' => $cdekOrder->id, 'status_code' => $statusCode,
            ]);
        }

        $cdekOrder->update([
            'cdek_uuid' => $order['uuid'], 'cdek_number' => $order['cdek_number'] ?? null,
            'creation_state' => $creation['state'], 'status_code' => $statusCode,
            'status_name' => $latest['name'] ?? null, 'internal_status' => CdekStatus::internal($statusCode),
            'tracking_url' => $tracking, 'last_synced_at' => now(), 'last_error' => $creation['error'],
        ]);
        if ($statusCode !== '') {
            $statusAt = filled($latest['date_time'] ?? null)
                ? CarbonImmutable::parse($latest['date_time'])->format('Y-m-d H:i:s')
                : null;
            CdekStatusEvent::firstOrCreate([
                'cdek_order_id' => $cdekOrder->id,
                'status_code' => $statusCode,
                'status_at' => $statusAt,
            ], [
                'source' => 'polling', 'status_name' => $latest['name'] ?? null, 'payload' => $order,
            ]);
        }
        $this->upsertShipment($cdekOrder->fresh(), $order);

        if ($creation['state'] === 'INVALID') {
            // Заявка отклонена: посылки нет, поэтому статус заказа не меняем и
            // клиенту ничего не отправляем — сообщаем менеджеру.
            $this->reportRejected($cdekOrder->fresh('order'), (string) $creation['error'], $wasRejected && $previousError === $creation['error']);
            return;
        }

        $this->syncConfiguredOrderStatus($cdekOrder->fresh('order'), $statusCode);
        // Защита: только свежие смены статуса (config/delivery_notifications.php), чтобы не слать запоздалые сообщения.
        if ($previousStatus !== $statusCode && \App\Services\Notifications\DeliveryNotificationGuard::allows($latest['date_time'] ?? null)) {
            try {
                $this->notificationService->notify($cdekOrder->fresh('order'), $statusCode);
            } catch (\Throwable $exception) {
                Log::error('Failed to queue CDEK delivery customer notification', [
                    'order_id' => $cdekOrder->order_id,
                    'cdek_order_id' => $cdekOrder->id,
                    'status_code' => $statusCode,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    /**
     * Итог создания заявки по ответу СДЭК.
     *
     * POST /v2/orders асинхронный: сразу после него СДЭК отвечает «принято», а
     * проверку заявки (телефон, габариты, тариф…) завершает позже. Реальный итог
     * лежит в `requests[].state` и `requests[].errors`, а не в самом факте, что
     * заказ нашёлся по номеру. Раньше любой найденный заказ помечался
     * SUCCESSFUL, а ошибки валидации терялись.
     *
     * @return array{state:string,error:?string}
     */
    private function creationOutcome(array $response, array $order, array $latest, string $statusCode, CdekOrder $cdekOrder): array
    {
        $requests = collect($response['requests'] ?? []);
        $create = $requests->firstWhere('type', 'CREATE') ?? $requests->first() ?? [];
        $state = strtoupper((string) ($create['state'] ?? ''));

        if ($state === 'INVALID' || CdekStatus::isFailure($statusCode)) {
            $messages = collect($create['errors'] ?? [])
                ->map(fn ($error) => trim((string) ($error['message'] ?? $error['code'] ?? '')))
                ->filter()->unique()->implode('; ');

            return [
                'state' => 'INVALID',
                'error' => $messages !== '' ? $messages : 'СДЭК не принял заявку: '.($latest['name'] ?? 'некорректный заказ').'.',
            ];
        }

        if ($state === 'SUCCESSFUL' || ! empty($order['cdek_number'])) {
            return ['state' => 'SUCCESSFUL', 'error' => null];
        }

        // СДЭК ещё проверяет заявку: оставляем текущее состояние.
        return ['state' => $cdekOrder->creation_state ?: 'ACCEPTED', 'error' => $cdekOrder->last_error];
    }

    /** Фиксирует отказ СДЭК в логе и истории заказа (один раз на одну и ту же причину). */
    private function reportRejected(CdekOrder $cdekOrder, string $error, bool $alreadyReported): void
    {
        if ($alreadyReported) return;

        Log::warning('CDEK rejected the order request', [
            'order_id' => $cdekOrder->order_id, 'cdek_order_id' => $cdekOrder->id, 'error' => $error,
        ]);

        try {
            if ($cdekOrder->order) {
                app(OrderHistoryService::class)->logNote(
                    $cdekOrder->order,
                    "СДЭК не принял заявку: {$error} Посылка не отправлена — исправьте данные и создайте заявку заново.",
                );
            }
        } catch (\Throwable $exception) {
            Log::error('Failed to write CDEK rejection to order history', ['order_id' => $cdekOrder->order_id, 'error' => $exception->getMessage()]);
        }
    }

    public function calculateRate(Order $order): Collection { return collect(); }
    public function createShipment(Order $order): Shipment { throw new \RuntimeException('Оформление СДЭК выполняется после подтверждения оплаты.'); }
    public function getTrackingInfo(string $trackingNumber): array { return $this->client->request('GET', '/v2/orders', query: ['cdek_number' => $trackingNumber])['data']; }
    public function cancel(CdekOrder $cdekOrder): array
    {
        if (! $cdekOrder->cdek_uuid) throw new InvalidArgumentException('Заявка СДЭК ещё не создана.');
        return $this->client->request('DELETE', '/v2/orders/'.$cdekOrder->cdek_uuid, cdekOrderId: $cdekOrder->id);
    }

    public function printWaybill(CdekOrder $cdekOrder): array
    {
        if (! $cdekOrder->cdek_uuid) throw new InvalidArgumentException('Заявка СДЭК ещё не создана.');
        $result = $this->client->request(
            'POST',
            '/v2/print/orders',
            ['orders' => [['order_uuid' => $cdekOrder->cdek_uuid]], 'format' => 'pdf'],
            cdekOrderId: $cdekOrder->id,
        );

        return $this->resolvePrintUrl($result, '/v2/print/orders', $cdekOrder->id);
    }

    public function printBarcode(CdekOrder $cdekOrder): array
    {
        if (! $cdekOrder->cdek_uuid) throw new InvalidArgumentException('Заявка СДЭК ещё не создана.');
        $result = $this->client->request(
            'POST',
            '/v2/print/barcodes',
            ['orders' => [['order_uuid' => $cdekOrder->cdek_uuid]], 'format' => 'A6'],
            cdekOrderId: $cdekOrder->id,
        );

        return $this->resolvePrintUrl($result, '/v2/print/barcodes', $cdekOrder->id);
    }

    /**
     * СДЭК отвечает 202 (принято, документ генерируется) без url — поллим
     * запрос печати, пока не появится ссылка на готовый PDF (url приходит
     * вложенным в data.entity.url).
     */
    private function resolvePrintUrl(array $result, string $path, ?int $cdekOrderId): array
    {
        $normalize = function (array $response): ?array {
            $url = data_get($response, 'data.url') ?? data_get($response, 'data.entity.url');
            if (! $url) return null;
            $response['data']['url'] = $url;

            return $response;
        };

        if (! $result['successful']) return $result;
        if ($ready = $normalize($result)) return $ready;

        $uuid = data_get($result, 'data.entity.uuid');
        if (! $uuid) return $result;

        for ($attempt = 0; $attempt < 10; $attempt++) {
            usleep(500_000);
            $polled = $this->client->request('GET', $path.'/'.$uuid, cdekOrderId: $cdekOrderId);
            if ($ready = $normalize($polled)) return $ready;
        }

        return $result;
    }

    /**
     * Готовый PDF накладной (ссылки СДЭК требуют OAuth — скачиваем на
     * сервере и отдаём браузеру прокси-ответом).
     */
    public function printWaybillPdf(CdekOrder $cdekOrder): ?string
    {
        $result = $this->printWaybill($cdekOrder);
        $url = data_get($result, 'data.url');
        if (! $result['successful'] || ! $url) return null;

        return $this->client->download($url, $cdekOrder->id);
    }

    /**
     * Готовый PDF штрих-кодов (см. printWaybillPdf).
     */
    public function printBarcodePdf(CdekOrder $cdekOrder): ?string
    {
        $result = $this->printBarcode($cdekOrder);
        $url = data_get($result, 'data.url');
        if (! $result['successful'] || ! $url) return null;

        return $this->client->download($url, $cdekOrder->id);
    }
    public function webhooks(): array
    {
        $result = $this->client->request('GET', '/v2/webhooks');
        if (! $result['successful']) return $result;
        $result['data'] = array_is_list($result['data']) ? $result['data'] : ($result['data']['webhooks'] ?? []);
        return $result;
    }
    public function registerWebhook(string $url): array { return $this->client->request('POST', '/v2/webhooks', ['type' => 'ORDER_STATUS', 'url' => $url]); }
    public function deleteWebhook(string $uuid): array { return $this->client->request('DELETE', '/v2/webhooks/'.$uuid); }
    public function cancelShipment(Shipment $shipment): bool { return false; }
    public function printLabel(Shipment $shipment): string { return ''; }

    // Legacy admin endpoints keep their response shape while using API v2.
    public function get_offices(string $countryCode = 'ru', ?int $cityCode = null, ?int $regionCode = null, ?string $cityName = null, bool $searchRegions = true, bool $locationsOnly = false): array
    {
        $city = $cityCode ? ['code' => $cityCode] : (filled($cityName) ? collect($this->cities($cityName, $countryCode))->first() : null);
        return collect($this->pickupPoints(['country_code' => $countryCode, 'city_code' => $city['code'] ?? null]))->map(fn (array $point) => [
            'code' => $point['code'] ?? null, 'name' => $point['name'] ?? null, 'type' => $point['type'] ?? null,
            'address' => data_get($point, 'location.address'), 'full_address' => data_get($point, 'location.address_full'),
            'city' => data_get($point, 'location.city'), 'postal_code' => data_get($point, 'location.postal_code'),
            'region' => data_get($point, 'location.region'), 'longitude' => data_get($point, 'location.longitude'),
            'latitude' => data_get($point, 'location.latitude'), 'work_time' => $point['work_time'] ?? null,
            'is_dressing_room' => $point['is_dressing_room'] ?? false, 'city_code' => $city['code'] ?? null,
        ])->all();
    }
    public function location_cities(Request $request): array { return $this->cities((string) $request->input('city', ''), (string) $request->input('country_code', 'RU')); }
    public function location_regions(Request $request): array { return []; }

    /** Add the admin-configured presentation without changing CDEK's source tariff name. */
    private function presentTariff(array $tariff, string $deliveryType, int $daysOffset): array
    {
        $sourceName = (string) ($tariff['tariff_name'] ?? 'Тариф СДЭК');
        $display = $this->settings['tariff_display'] ?? [];
        $custom = $display['custom_names'][(string) ($tariff['tariff_code'] ?? '')] ?? [];
        $fullName = filled($custom['name'] ?? null) ? (string) $custom['name'] : $sourceName;
        $shortName = filled($custom['short_name'] ?? null) ? (string) $custom['short_name'] : preg_replace('/^(Посылка|Экономичная посылка|Магистральный экспресс)\s+/ui', '', $fullName);
        $deliveryName = match ($deliveryType) {
            'courier' => 'СДЭК: Курьерская доставка',
            'postamat' => 'СДЭК: Постамат',
            default => 'СДЭК: Пункт выдачи',
        };
        $title = match ($display['name_source'] ?? 'delivery') {
            'full' => $fullName,
            'short' => $shortName,
            default => $deliveryName,
        };
        $description = match ($display['description_source'] ?? 'full') {
            'delivery' => $deliveryName,
            'short' => $shortName,
            'description' => $sourceName,
            default => $fullName,
        };

        return [
            'tariff_code' => $tariff['tariff_code'], 'tariff_name' => $sourceName,
            'display_name' => $title, 'display_description' => $description,
            'show_tariff_label' => (bool) ($display['show_label'] ?? true),
            'delivery_mode' => $tariff['delivery_mode'], 'price' => $this->checkoutPrice((float) $tariff['delivery_sum']), 'currency' => 'RUB',
            'period' => ['min' => (int) $tariff['period_min'] + $daysOffset, 'max' => (int) $tariff['period_max'] + $daysOffset],
            'delivery_date_range' => $tariff['delivery_date_range'] ?? null,
        ];
    }

    /**
     * Settings page stores only fields changed by a manager. A legacy record
     * may contain null/empty placeholders; those must not overwrite protected
     * operational values from .env (CDEK OAuth and sender data).
     */
    private function withoutEmptyOverrides(array $settings): array
    {
        $result = [];
        foreach ($settings as $key => $value) {
            if (is_array($value)) {
                $nested = $this->withoutEmptyOverrides($value);
                if ($nested !== []) $result[$key] = $nested;
            } elseif ($value !== null && $value !== '') {
                $result[$key] = $value;
            }
        }
        return $result;
    }

    private function assertSenderConfigured(): void
    {
        $sender = $this->settings['sender'] ?? [];
        if (! filled($sender['city_code'] ?? null) || ! filled($sender['address'] ?? null)) {
            throw new InvalidArgumentException('Заполните CDEK_DELIVERY_SENDER_CITY_CODE и CDEK_DELIVERY_SENDER_ADDRESS.');
        }
    }
    private function senderLocation(): array { $sender = $this->settings['sender']; return array_filter(['code' => (int) $sender['city_code'], 'postal_code' => $sender['postal_code'] ?? null, 'address' => $sender['address']]); }
    private function deliveryModes(string $deliveryType): array
    {
        $modes = match ($deliveryType) {
            'courier' => [1, 3],
            'postamat' => [6, 7],
            default => [2, 4],
        };
        return match ($this->settings['tariff_mode'] ?? 'any') {
            'dver' => array_values(array_intersect($modes, [1, 2, 6])),
            'sklad' => array_values(array_intersect($modes, [3, 4, 7])),
            default => $modes,
        };
    }
    private function checkoutPrice(float $price): float
    {
        $rules = $this->settings['price_rules'] ?? [];
        $price += max(0, (float) ($rules['add_cost'] ?? 0));
        return match ((string) ($rules['rounded'] ?? '0')) {
            '1' => (float) ceil($price),
            '2' => (float) floor($price),
            default => round($price, 2),
        };
    }
    private function additionalServices(): array
    {
        $services = $this->settings['services'] ?? [];
        // Service codes are CDEK API v2 identifiers. They are sent only for
        // a real order; the calculator determines their availability itself.
        return array_values(array_filter([
            ! empty($services['fitting']) ? ['code' => 'TRYING_ON'] : null,
            ! empty($services['partial_delivery']) ? ['code' => 'PART_DELIV'] : null,
            ! empty($services['no_inspection']) ? ['code' => 'NOT_INSPECTION'] : null,
        ]));
    }
    private function orderPriceModifiers(array $items): array
    {
        $rules = $this->settings['price_rules'] ?? [];
        $deliveryCost = max(0, (float) ($rules['add_rko'] ?? 0));
        $extraCost = max(0, (float) ($rules['add_drc'] ?? 0));
        $threshold = max(0, (float) ($rules['add_drc_adv'] ?? 0));
        $orderTotal = collect($items)->sum(fn (array $item) => (float) $item['price'] * (int) $item['quantity']);
        $vatRate = data_get($this->settings, 'delivery_vat');
        $vat = in_array((int) $vatRate, [0, 5, 7, 10, 16, 22], true) ? (int) $vatRate : null;
        $result = [];
        if ($deliveryCost > 0) $result['delivery_recipient_cost'] = array_filter(['value' => $deliveryCost, 'vat_rate' => $vat], fn ($value) => $value !== null);
        if ($extraCost > 0 && $threshold > 0 && $orderTotal <= $threshold) {
            $result['delivery_recipient_cost_adv'] = [array_filter(['threshold' => (int) $threshold, 'sum' => $extraCost, 'vat_rate' => $vat], fn ($value) => $value !== null)];
        }
        return $result;
    }
    private function package(array $items, string $number): array
    {
        // items[].payment.value в API СДЭК — сумма, которую получатель платит при
        // получении (наложенный платёж). Заказы в СДЭК оформляются только после
        // оплаты на сайте (CreateCdekOrderJob), поэтому с получателя ничего не
        // взимаем: всегда 0. Объявленная ценность задаётся отдельно (cost).
        $items = array_values($items);
        $fallback = $this->settings['default_package'] ?? [];
        $measurements = array_map(fn (array $item) => CdekParcel::measure($item, $fallback), $items);
        $useOrderFallback = ($this->settings['default_weight_scope'] ?? 'item') === 'order'
            && collect($items)->contains(fn (array $item) => CdekParcel::grams($item['weight'] ?? null) === null);
        $weight = $useOrderFallback
            ? max(1, (int) ($fallback['weight'] ?? 500))
            : max(1, (int) collect($measurements)->sum(fn (array $item) => $item['weight'] * $item['quantity']));
        $size = CdekParcel::dimensions($measurements);

        return [
            'number' => Str::limit($number, 30, ''), 'weight' => $weight,
            'length' => $size['length'], 'width' => $size['width'], 'height' => $size['height'],
            'items' => array_map(fn (array $item, int $index) => [
                'name' => Str::limit((string) ($item['name'] ?? 'Товар'), 255, ''),
                'ware_key' => (string) ($item['sku'] ?? $item['id'] ?? 'item'),
                'payment' => ['value' => 0.0],
                'cost' => $this->declaredCost((float) ($item['price'] ?? 0)),
                'amount' => $measurements[$index]['quantity'],
                'weight' => $measurements[$index]['weight'],
            ], $items, array_keys($items)),
        ];
    }

    /**
     * Бросает InvalidArgumentException, если посылка не поместится в выбранный
     * постамат. Если данных о точке нет, решение остаётся за СДЭК.
     */
    private function assertParcelFits(string $deliveryType, ?string $pointCode, array $package): void
    {
        if ($deliveryType !== 'postamat' || ! filled($pointCode)) return;

        $point = $this->findPoint((string) $pointCode);
        if (! $point) return;

        $error = CdekParcel::postamatFitError($point, (int) $package['weight'], [
            'length' => (int) $package['length'], 'width' => (int) $package['width'], 'height' => (int) $package['height'],
        ]);
        if ($error) throw new InvalidArgumentException($error);
    }

    /** Пункт выдачи/постамат по коду; кэш на 10 минут, чтобы не ходить в СДЭК на каждый расчёт. */
    private function findPoint(string $code): ?array
    {
        return Cache::remember("cdek:point:{$code}", now()->addMinutes(10), fn () => $this->pickupPoints(['code' => $code, 'type' => 'ALL'])[0] ?? null);
    }
    private function declaredCost(float $price): float
    {
        $declared = $this->settings['declared'] ?? [];
        if ((float) ($declared['value'] ?? 0) > 0) return (float) $declared['value'];
        if ((float) ($declared['percent'] ?? 0) > 0) return round($price * (float) $declared['percent'] / 100, 2);
        return $price;
    }
    private function syncConfiguredOrderStatus(CdekOrder $cdekOrder, string $statusCode): void
    {
        if (empty($this->settings['use_import']) || ! $cdekOrder->order) return;
        $legacyCode = match ($statusCode) {
            'CREATED' => '1', 'ACCEPTED' => '3', 'DELIVERED' => '4',
            'NOT_DELIVERED' => '5', 'RETURNED_TO_SENDER' => '18',
            'IN_POSTAMAT' => '29', default => '0',
        };
        $shopStatus = collect($this->settings['status_mapping'] ?? [])
            ->filter(fn ($cdekCode) => (string) $cdekCode === $legacyCode)
            ->keys()->first();
        $target = match ($shopStatus) {
            'new' => \App\Enums\OrderStatus::NEW,
            'processing', 'approved', 'return_process' => \App\Enums\OrderStatus::PROCESSING,
            'shipped', 'exported' => \App\Enums\OrderStatus::SHIPPED,
            'delivered' => \App\Enums\OrderStatus::DELIVERED,
            'cancelled' => \App\Enums\OrderStatus::CANCELLED,
            'returned' => \App\Enums\OrderStatus::PRODUCT_RETURN,
            default => null,
        };
        if ($target && $cdekOrder->order->status !== $target) app(OrderCreationService::class)->updateOrderStatus($cdekOrder->order, $target);
    }
    private function checkoutItem(array $item): array
    {
        $model = $item['model'] ?? null;
        $product = $model?->product;

        return [
            'id' => $model?->id,
            'name' => $item['name'] ?? $model?->name ?? $product?->name ?? 'Товар',
            'sku' => $model?->sku ?? $product?->sku,
            'price' => (float) ($item['final_price'] ?? 0),
            'quantity' => (int) ($item['quantity'] ?? 1),
            'weight' => CdekParcel::firstPositive($model?->weight, $product?->weight),
            'length' => CdekParcel::firstPositive($model?->length, $product?->length),
            'width' => CdekParcel::firstPositive($model?->width, $product?->width),
            'height' => CdekParcel::firstPositive($model?->height, $product?->height),
        ];
    }
    private function orderItems(Order $order): array { return $order->loadMissing('items.product', 'items.variant')->items->map(fn ($item) => ['id' => $item->id, 'name' => $item->product?->name ?? $item->legacy_name ?? 'Товар', 'sku' => $item->variant?->sku ?? $item->product?->sku ?? $item->id, 'price' => (float) $item->price, 'quantity' => (int) $item->quantity, 'weight' => CdekParcel::firstPositive($item->variant?->weight, $item->product?->weight), 'length' => CdekParcel::firstPositive($item->variant?->length, $item->product?->length), 'width' => CdekParcel::firstPositive($item->variant?->width, $item->product?->width), 'height' => CdekParcel::firstPositive($item->variant?->height, $item->product?->height)])->all(); }

    /**
     * Отправление под заказ. `shipping_address`, `recipient_name` и
     * `recipient_phone` в таблице NOT NULL без дефолта, а `status_id` —
     * внешний ключ: без этих полей MySQL в strict-режиме валил всю
     * синхронизацию статусов (PollCdekDeliveryStatusesJob падал на каждом
     * заказе).
     */
    private function upsertShipment(CdekOrder $cdekOrder, array $payload): void
    {
        $order = $cdekOrder->order->loadMissing('address');
        $address = $order->address;
        $recipientName = trim(implode(' ', array_filter([
            $address?->recipient_last_name, $address?->recipient_first_name, $address?->recipient_middle_name,
        ]))) ?: 'Покупатель';
        $delivery = $order->delivery_data ?? [];

        $shipment = Shipment::updateOrCreate(['order_id' => $cdekOrder->order_id], [
            'delivery_method_id' => $order->delivery_method_id,
            'status_id' => ShipmentStatus::idFor($cdekOrder->internal_status ?: ShipmentStatus::NEW),
            'tracking_number' => $cdekOrder->cdek_number,
            'provider_data' => $payload,
            'cost' => $cdekOrder->price ?? 0,
            'shipping_address' => json_encode($order->delivery_address, JSON_UNESCAPED_UNICODE),
            'city' => $delivery['destination']['city'] ?? $address?->city,
            'tariff_code' => $cdekOrder->tariff_code,
            'location_code' => $cdekOrder->pvz_code,
            'recipient_name' => $recipientName,
            'recipient_phone' => $address?->recipient_phone ?? $order->client?->phone ?? '',
        ]);
        $cdekOrder->update(['shipment_id' => $shipment->id]);
        // Не используем общие ключи tracking_url/tracking_number в delivery_data:
        // Яндекс.Доставка тоже сохраняет их, из-за чего данные разных служб
        // могли отображаться как относящиеся к одному провайдеру.
        unset($delivery['tracking_url'], $delivery['tracking_number']);
        $legacyMeta = is_array($order->legacy_meta) ? $order->legacy_meta : [];
        if (filled($cdekOrder->cdek_number)) {
            $legacyMeta['cdek_track_number'] = $cdekOrder->cdek_number;
        }

        $attributes = [
            'delivery_data' => array_merge($delivery, [
                'cdek_number' => $cdekOrder->cdek_number,
                'cdek_tracking_url' => $cdekOrder->tracking_url,
            ]),
            'legacy_meta' => $legacyMeta ?: null,
        ];

        // orders.tracking_number — легаси-поле «Трек-номер ЯД». Убираем из
        // него только тот номер, который ранее автоматически записал СДЭК.
        if ($order->tracking_number === $cdekOrder->cdek_number) {
            $attributes['tracking_number'] = null;
        }

        $order->update($attributes);
    }
}
