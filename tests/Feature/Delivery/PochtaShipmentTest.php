<?php

namespace Tests\Feature\Delivery;

use App\Enums\OrderStatus;
use App\Jobs\PushOrderTracksToMoySkladJob;
use App\Jobs\SyncOrderToMoySkladJob;
use App\Models\DeliveryMethod;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PochtaBatch;
use App\Models\PochtaShipment;
use App\Models\User;
use App\Services\Delivery\Pochta\PochtaShipmentException;
use App\Services\Delivery\Pochta\PochtaShipmentService;
use App\Services\Delivery\PochtaDeliveryService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Отправления Почты России из админки: создание в «Новых», удаление, партии, документы, трек и «Отгружен».
 * Запросы к Почте подменены, а любой другой запрос запрещён: в копии сервера лежат настоящие ключи.
 */
class PochtaShipmentTest extends TestCase
{
    use DatabaseTransactions;

    private const FUTURE = '2030-06-20';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Bus::fake();
        Http::preventStrayRequests();
        config([
            'services.pochta.enabled' => true,
            'services.pochta.public' => true,
            'services.pochta.token' => 'test-token',
            'services.pochta.login' => 'user@example.com',
            'services.pochta.password' => 'secret',
            'services.pochta.index_from' => null,
            'services.pochta.customs.tnved' => null,
        ]);
    }

    private function service(): PochtaShipmentService
    {
        return app(PochtaShipmentService::class);
    }

    private function method(string $code): DeliveryMethod
    {
        return DeliveryMethod::where('code', $code)->first() ?? DeliveryMethod::create([
            'code' => $code, 'name' => 'Метод '.$code, 'description' => $code, 'is_active' => true, 'settings' => [],
            'provider_class' => PochtaDeliveryService::class,
        ]);
    }

    /** @param  array<string, mixed>  $extra */
    private function order(string $code = 'russian_post_courier', array $extra = [], array $address = []): Order
    {
        $order = Order::create($extra + [
            'order_number' => 'PS-'.uniqid(), 'status' => 'processing', 'payment_status' => 'paid', 'total_amount' => 3000,
            'delivery_cost' => 300, 'delivery_method_id' => $this->method($code)->id, 'delivery_data' => [],
        ]);
        $order->address()->create($address + [
            'country' => 'Россия', 'region' => 'Новосибирская область', 'city' => 'Новосибирск', 'address' => 'Ленина, 1',
            'postal_code' => '630099', 'recipient_first_name' => 'Иван', 'recipient_last_name' => 'Иванов', 'recipient_phone' => '+7 (999) 000-00-00',
        ]);
        OrderItem::create(['order_id' => $order->id, 'quantity' => 2, 'price' => 1500, 'legacy_name' => 'Тестовый товар']);

        return $order->fresh();
    }

    /** Форма «Создать отправление» для курьера по России. */
    private function courierInput(array $override = []): array
    {
        return array_replace_recursive([
            'mail_type' => 'ONLINE_COURIER', 'mass' => 400, 'declared_value' => 3000,
            'recipient' => ['surname' => 'Иванов', 'given_name' => 'Иван', 'middle_name' => '', 'phone' => '+7 (999) 000-00-00'],
            'address' => ['index' => '630099', 'region' => 'Новосибирская обл', 'city' => 'Новосибирск', 'street' => 'Ленина', 'house' => '1', 'room' => '5'],
        ], $override);
    }

    private function internationalInput(array $override = []): array
    {
        return array_replace_recursive([
            'mail_type' => 'POSTAL_PARCEL', 'mass' => 500, 'declared_value' => 0,
            'recipient' => ['surname' => 'Мюллер', 'given_name' => 'Ганс', 'phone' => '+49 151 0000000'],
            'address' => ['country_code' => 'DE', 'index' => '10115', 'region' => 'Berlin', 'city' => 'Berlin', 'street' => 'Invalidenstrasse 5', 'house' => '5'],
            'customs' => ['entries_type' => 'SALE_OF_GOODS', 'entries' => [
                ['description' => 'Test goods', 'tnved_code' => '3307 90', 'amount' => 2, 'weight' => 200, 'value' => 1500.5, 'country_code' => 'RU'],
            ]],
        ], $override);
    }

    private function point(): array
    {
        return ['*/1.0/user-shipping-points' => Http::response([['enabled' => true, 'operator-postcode' => '188513', 'ops-address' => 'д.55А, д. Разбегаево']])];
    }

    /** Почта принимает отправление: в «Новых» его нет, создание отвечает result-id. */
    private function creatable(int $backlogId = 777): void
    {
        Http::fake($this->point() + [
            '*/1.0/backlog/search*' => Http::response([]),
            '*/2.0/user/backlog' => Http::response(['orders' => [['result-id' => $backlogId, 'barcode' => 'PRE-'.$backlogId]]]),
        ]);
    }

    private function created(Order $order, int $backlogId, string $mailType = 'ONLINE_COURIER'): PochtaShipment
    {
        return PochtaShipment::create([
            'order_id' => $order->id, 'backlog_id' => $backlogId, 'order_num' => (string) $order->order_number, 'state' => 'created',
            'mail_type' => $mailType, 'mail_category' => 'WITH_DECLARED_VALUE', 'mass' => 400, 'declared_value' => 300000,
        ]);
    }

    private function sentBodies(string $method, string $path): array
    {
        return Http::recorded()
            ->filter(fn (array $pair) => $pair[0]->method() === $method && str_contains($pair[0]->url(), $path))
            ->map(fn (array $pair) => $pair[0]->data())
            ->values()
            ->all();
    }

    // ------------------------------------------------------------------ точка сдачи и черновик

    public function test_shipping_point_comes_from_the_account_and_is_cached(): void
    {
        Http::fake($this->point());

        $this->assertSame('188513', $this->service()->shippingPoint()['index']);
        $this->service()->shippingPoint();

        Http::assertSentCount(1);
    }

    public function test_configured_index_wins_over_the_account_point(): void
    {
        config(['services.pochta.index_from' => '101000']);

        $this->assertSame('101000', $this->service()->shippingPoint()['index']);
        Http::assertNothingSent();
    }

    public function test_account_without_shipping_point_is_reported(): void
    {
        Http::fake(['*/1.0/user-shipping-points' => Http::response([['enabled' => false, 'operator-postcode' => '188513']])]);

        $this->expectException(PochtaShipmentException::class);
        $this->service()->shippingPoint();
    }

    public function test_draft_prefills_weight_declared_value_and_recipient(): void
    {
        Http::fake($this->point());
        $order = $this->order();

        $draft = $this->service()->draft($order);

        $this->assertSame('ONLINE_COURIER', $draft['mail_type']);
        $this->assertSame(160, $draft['mass'], 'Две единицы по 80 г (вес по умолчанию).');
        $this->assertSame(3000.0, (float) $draft['declared_value']);
        $this->assertSame('Иванов', $draft['recipient']['surname']);
        $this->assertSame('630099', $draft['address']['index']);
        $this->assertSame('DEFAULT', $draft['address']['type']);
        $this->assertSame('188513', $draft['shipping_point']['index']);
        $this->assertNull($draft['blocker']);
    }

    public function test_draft_of_an_office_order_uses_the_office_and_demand_address(): void
    {
        Http::fake($this->point());
        $order = $this->order('russian_post_office', ['delivery_data' => [
            'tariff_code' => 'ONLINE_PARCEL', 'pvz' => ['code' => '109012', 'address' => 'Москва, Никольская ул, 7'],
        ]]);

        $draft = $this->service()->draft($order);

        $this->assertSame('ONLINE_PARCEL', $draft['mail_type']);
        $this->assertSame('DEMAND', $draft['address']['type']);
        $this->assertSame('109012', $draft['address']['index']);
        $this->assertSame('109012', $draft['office']['index']);
    }

    public function test_draft_of_an_international_order_has_customs_entries_without_a_guessed_tnved(): void
    {
        Http::fake($this->point());
        $order = $this->order('international_pickup', [], ['country' => 'Германия', 'city' => 'Berlin', 'postal_code' => '10115']);

        $draft = $this->service()->draft($order);

        $this->assertTrue($draft['international']);
        $this->assertSame('SALE_OF_GOODS', $draft['customs']['entries_type']);
        $this->assertCount(1, $draft['customs']['entries']);
        $this->assertSame('', $draft['customs']['entries'][0]['tnved_code'], 'Код ТН ВЭД не выдумываем: его вводит менеджер или задаёт настройка.');
        $this->assertSame(1500.0, (float) $draft['customs']['entries'][0]['value']);
    }

    public function test_foreign_postcode_keeps_its_letters_in_the_draft(): void
    {
        Http::fake($this->point());
        $order = $this->order('international_pickup', [], ['country' => 'Великобритания', 'city' => 'London', 'postal_code' => 'SW1A 1AA']);

        $this->assertSame('SW1A 1AA', $this->service()->draft($order)['address']['index']);
    }

    public function test_default_tnved_comes_from_settings_when_configured(): void
    {
        Http::fake($this->point());
        config(['services.pochta.customs.tnved' => '330790']);

        $draft = $this->service()->draft($this->order('international_pickup', [], ['country' => 'Германия']));

        $this->assertSame('330790', $draft['customs']['entries'][0]['tnved_code']);
    }

    // ------------------------------------------------------------------ создание

    public function test_courier_shipment_is_created_with_the_expected_payload(): void
    {
        $this->creatable();
        $order = $this->order();

        ['shipment' => $shipment, 'adopted' => $adopted] = $this->service()->create($order, $this->courierInput(), 5);

        $this->assertFalse($adopted);
        $this->assertSame(777, $shipment->backlog_id);
        $this->assertSame('created', $shipment->state);
        $this->assertSame(300000, $shipment->declared_value);
        $this->assertSame(5, $shipment->created_by);

        $body = $this->sentBodies('PUT', '/2.0/user/backlog')[0];
        $this->assertCount(1, $body, 'Тело — список из одного заказа.');
        $payload = $body[0];
        $this->assertSame((string) $order->order_number, $payload['order-num']);
        $this->assertSame('ONLINE_COURIER', $payload['mail-type']);
        $this->assertSame('WITH_DECLARED_VALUE', $payload['mail-category']);
        $this->assertSame(300000, $payload['insr-value']);
        $this->assertSame(400, $payload['mass']);
        // «Курьер онлайн» с отметкой «Курьер» Почта отклоняет (проверено вживую).
        $this->assertArrayNotHasKey('courier', $payload);
        $this->assertSame('DEFAULT', $payload['address-type-to']);
        $this->assertSame(630099, $payload['index-to']);
        $this->assertSame(643, $payload['mail-direct']);
        $this->assertSame('188513', $payload['postoffice-code']);
        $this->assertSame('Ленина', $payload['street-to']);
        $this->assertSame('1', $payload['house-to']);
        $this->assertSame('5', $payload['room-to']);
        $this->assertSame('Иванов Иван', $payload['recipient-name']);
        $this->assertSame(79990000000, $payload['tel-address'], 'Телефон — число из одних цифр.');
        $this->assertFalse($payload['fragile']);
        $this->assertArrayNotHasKey('customs-declaration', $payload);
        $this->assertArrayNotHasKey('payment', $payload, 'Наложенного платежа нет: заказы предоплаченные.');
    }

    public function test_office_shipment_is_addressed_to_the_office_index_on_demand(): void
    {
        $this->creatable();
        $order = $this->order('russian_post_office', ['delivery_data' => ['tariff_code' => 'ONLINE_PARCEL']]);

        $this->service()->create($order, $this->courierInput([
            'mail_type' => 'ONLINE_PARCEL',
            'address' => ['index' => '109012', 'region' => 'Москва', 'city' => 'Москва', 'street' => '', 'house' => ''],
        ]));

        $payload = $this->sentBodies('PUT', '/2.0/user/backlog')[0][0];
        $this->assertSame('ONLINE_PARCEL', $payload['mail-type']);
        $this->assertSame('DEMAND', $payload['address-type-to']);
        $this->assertSame(109012, $payload['index-to']);
        $this->assertArrayNotHasKey('courier', $payload);
        $this->assertArrayNotHasKey('street-to', $payload);
    }

    public function test_international_shipment_carries_the_customs_declaration(): void
    {
        $this->creatable();
        $order = $this->order('international_pickup', [], ['country' => 'Германия']);

        $this->service()->create($order, $this->internationalInput());

        $payload = $this->sentBodies('PUT', '/2.0/user/backlog')[0][0];
        $this->assertSame('POSTAL_PARCEL', $payload['mail-type']);
        $this->assertSame('ORDINARY', $payload['mail-category']);
        $this->assertSame((int) config('pochta_countries.DE'), $payload['mail-direct']);
        $this->assertSame('10115', $payload['str-index-to']);
        $this->assertSame('SURFACE', $payload['transport-type']);
        $this->assertArrayNotHasKey('index-to', $payload);
        $this->assertArrayNotHasKey('insr-value', $payload);

        $customs = $payload['customs-declaration'];
        $this->assertSame('RUB', $customs['currency']);
        $this->assertSame('SALE_OF_GOODS', $customs['entries-type']);
        $this->assertSame([[
            'description' => 'Test goods', 'tnved-code' => '330790', 'amount' => 2, 'weight' => 200,
            'value' => 150050, 'country-code' => 643,
        ]], $customs['customs-entries'], 'Цена за единицу в копейках, ТН ВЭД из одних цифр, страна — код Почты.');
    }

    public function test_ems_to_a_foreign_country_is_marked_with_goods(): void
    {
        $this->creatable();
        $order = $this->order('international_courier', [], ['country' => 'Германия']);

        $this->service()->create($order, $this->internationalInput(['mail_type' => 'EMS']));

        $payload = $this->sentBodies('PUT', '/2.0/user/backlog')[0][0];
        $this->assertSame('EMS', $payload['mail-type']);
        $this->assertTrue($payload['with-goods']);
    }

    public function test_international_order_without_customs_data_is_refused_before_any_request(): void
    {
        Http::fake($this->point());
        $order = $this->order('international_pickup', [], ['country' => 'Германия']);

        try {
            $this->service()->create($order, $this->internationalInput(['customs' => ['entries' => [['description' => 'Test', 'tnved_code' => '', 'amount' => 1, 'weight' => 100, 'value' => 10]]]]));
            $this->fail('Без кода ТН ВЭД отправление создаваться не должно.');
        } catch (PochtaShipmentException $exception) {
            $this->assertStringContainsString('ТН ВЭД', implode(' ', $exception->errors));
        }

        $this->assertEmpty($this->sentBodies('PUT', '/2.0/user/backlog'));
        $this->assertSame(0, PochtaShipment::where('order_id', $order->id)->count());
    }

    public function test_unknown_country_and_missing_customs_are_refused(): void
    {
        Http::fake($this->point());
        $order = $this->order('international_pickup', [], ['country' => 'Германия']);

        $input = $this->internationalInput(['address' => ['country_code' => 'RU']]);
        $input['customs']['entries'] = [];

        try {
            $this->service()->create($order, $input);
            $this->fail('Россия не международное направление.');
        } catch (PochtaShipmentException $exception) {
            $this->assertStringContainsString('страну', implode(' ', $exception->errors));
            $this->assertStringContainsString('декларац', implode(' ', $exception->errors));
        }
    }

    public function test_courier_order_without_street_and_house_is_refused(): void
    {
        Http::fake($this->point());
        $order = $this->order();

        $this->expectException(PochtaShipmentException::class);
        $this->expectExceptionMessage('улица и дом');
        $this->service()->create($order, $this->courierInput(['address' => ['street' => '', 'house' => '']]));
    }

    public function test_too_heavy_small_packet_is_refused(): void
    {
        Http::fake($this->point());
        $order = $this->order('international_pickup', [], ['country' => 'Германия']);

        $this->expectException(PochtaShipmentException::class);
        $this->expectExceptionMessage('больше допустимого');
        $this->service()->create($order, $this->internationalInput(['mail_type' => 'SMALL_PACKET', 'mass' => 2500]));
    }

    public function test_shipment_is_refused_for_unpaid_non_pochta_and_closed_orders(): void
    {
        Http::fake($this->point());

        $unpaid = $this->order('russian_post_courier', ['payment_status' => 'pending']);
        $cancelled = $this->order('russian_post_courier', ['status' => 'cancelled']);
        $cdek = $this->order('cdek_pickup');

        foreach ([$unpaid, $cancelled, $cdek] as $order) {
            try {
                $this->service()->create($order, $this->courierInput());
                $this->fail('Отправление не должно создаваться для заказа №'.$order->order_number);
            } catch (PochtaShipmentException $exception) {
                $this->assertSame(422, $exception->status);
            }
        }

        $this->assertEmpty($this->sentBodies('PUT', '/2.0/user/backlog'));
        $this->assertSame(0, PochtaShipment::count());
    }

    public function test_shipment_is_refused_when_one_already_exists(): void
    {
        $this->creatable();
        $order = $this->order();
        $this->service()->create($order, $this->courierInput());

        try {
            $this->service()->create($order, $this->courierInput());
            $this->fail('Второе отправление для заказа недопустимо.');
        } catch (PochtaShipmentException $exception) {
            $this->assertSame(409, $exception->status);
        }

        $this->assertCount(1, $this->sentBodies('PUT', '/2.0/user/backlog'));
    }

    public function test_pochta_error_in_a_successful_response_leaves_no_local_row(): void
    {
        Http::fake($this->point() + [
            '*/1.0/backlog/search*' => Http::response([]),
            '*/2.0/user/backlog' => Http::response(['orders' => [], 'errors' => [[
                'position' => 0, 'error-codes' => [['code' => 'EMPTY_INDEX_TO', 'description' => 'x'], ['code' => 'ILLEGAL_MASS', 'description' => 'y', 'details' => 'мало']],
            ]]]),
        ]);
        $order = $this->order();

        try {
            $this->service()->create($order, $this->courierInput());
            $this->fail('Ответ с errors — это отказ.');
        } catch (PochtaShipmentException $exception) {
            $this->assertStringContainsString('Почтовый индекс не указан', $exception->getMessage());
            $this->assertStringContainsString('Масса некорректна (мало)', $exception->getMessage());
        }

        $this->assertSame(0, PochtaShipment::where('order_id', $order->id)->count());
    }

    public function test_http_failure_of_pochta_is_reported_as_unavailable(): void
    {
        Http::fake($this->point() + [
            '*/1.0/backlog/search*' => Http::response([]),
            '*/2.0/user/backlog' => Http::response(['desc' => 'boom'], 500),
        ]);

        try {
            $this->service()->create($this->order(), $this->courierInput());
            $this->fail();
        } catch (PochtaShipmentException $exception) {
            $this->assertSame(502, $exception->status);
        }
    }

    public function test_existing_backlog_order_is_adopted_instead_of_creating_a_duplicate(): void
    {
        $order = $this->order();
        Http::fake($this->point() + [
            '*/1.0/backlog/search*' => Http::response([
                ['id' => 555, 'order-num' => 'someone-else', 'is-deleted' => false],
                ['id' => 556, 'order-num' => (string) $order->order_number, 'is-deleted' => true],
                ['id' => 557, 'order-num' => (string) $order->order_number, 'is-deleted' => false, 'barcode' => 'OLD', 'mail-type' => 'ONLINE_COURIER', 'mail-category' => 'ORDINARY', 'mass' => 350],
            ]),
        ]);

        ['shipment' => $shipment, 'adopted' => $adopted] = $this->service()->create($order, $this->courierInput());

        $this->assertTrue($adopted);
        $this->assertSame(557, $shipment->backlog_id);
        $this->assertSame(350, $shipment->mass);
        $this->assertEmpty($this->sentBodies('PUT', '/2.0/user/backlog'), 'Второе отправление создаваться не должно.');
    }

    public function test_no_shipment_is_created_when_the_backlog_search_fails(): void
    {
        Http::fake($this->point() + ['*/1.0/backlog/search*' => Http::response([], 500)]);

        try {
            $this->service()->create($this->order(), $this->courierInput());
            $this->fail();
        } catch (PochtaShipmentException $exception) {
            $this->assertSame(502, $exception->status);
        }

        $this->assertEmpty($this->sentBodies('PUT', '/2.0/user/backlog'));
    }

    // ------------------------------------------------------------------ удаление

    public function test_shipment_is_deleted_from_pochta_and_kept_as_deleted_while_in_new(): void
    {
        Http::fake(['*/1.0/backlog' => Http::response(['result-ids' => [777]])]);
        $shipment = $this->created($this->order(), 777);

        $this->service()->delete($shipment);

        $this->assertSame([[777]], $this->sentBodies('DELETE', '/1.0/backlog'));
        $this->assertSame(PochtaShipment::DELETED, $shipment->refresh()->state);
    }

    public function test_deleted_shipment_goes_to_the_deleted_tab_and_the_order_can_be_sent_again(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $order = $this->order();
        $shipment = $this->created($order, 790);
        Http::fake(['*/1.0/backlog' => Http::response(['result-ids' => [790]])]);
        $this->deleteJson("/api/orders/{$order->id}/pochta/shipment")->assertOk();

        $deleted = collect($this->getJson('/api/pochta/shipments?tab=deleted')->assertOk()->json('rows'));
        $this->assertSame((string) $order->order_number, (string) $deleted->firstWhere('order_id', $order->id)['order_number']);

        // В «Заказах» заказ снова с черновиком, карточка заказа отправления не видит.
        $pending = collect($this->getJson('/api/pochta/shipments?tab=pending')->assertOk()->json('rows'))->firstWhere('order_id', $order->id);
        $this->assertNull($pending['shipment']);
        $this->assertSame('ONLINE_COURIER', $pending['draft']['mail_type']);
        $this->getJson("/api/orders/{$order->id}/pochta/shipment")->assertOk()->assertJsonPath('shipment', null);
        $this->postJson('/api/pochta/batches', ['shipment_ids' => [$shipment->id], 'confirm' => true])->assertStatus(409);

        // Повторное создание перезаписывает удалённую строку: одна строка на заказ.
        $this->creatable(791);
        $this->service()->create($order, $this->courierInput());
        $this->assertSame(1, PochtaShipment::where('order_id', $order->id)->count());
        $this->assertSame(['created', 791], [$shipment->refresh()->state, (int) $shipment->backlog_id]);
        $this->assertNull(collect($this->getJson('/api/pochta/shipments?tab=deleted')->json('rows'))->firstWhere('order_id', $order->id));
    }

    public function test_shipment_in_a_batch_cannot_be_deleted_and_pochta_is_not_called(): void
    {
        $shipment = $this->created($this->order(), 778);
        $shipment->update(['state' => 'in_batch', 'batch_name' => '1001']);

        try {
            $this->service()->delete($shipment);
            $this->fail();
        } catch (PochtaShipmentException $exception) {
            $this->assertSame(409, $exception->status);
        }

        Http::assertNothingSent();
        $this->assertNotNull(PochtaShipment::find($shipment->id));
    }

    public function test_shipment_already_gone_in_pochta_is_removed_locally_and_other_errors_keep_it(): void
    {
        Http::fakeSequence('*/1.0/backlog')
            ->push(['errors' => [['error-code' => 'NOT_FOUND', 'position' => 0]]])
            ->push(['errors' => [['error-code' => 'ACCESS_VIOLATION', 'position' => 0]]]);
        $gone = $this->created($this->order(), 781);
        $kept = $this->created($this->order(), 782);

        $this->service()->delete($gone);
        $this->assertSame(PochtaShipment::DELETED, $gone->refresh()->state);

        try {
            $this->service()->delete($kept);
            $this->fail();
        } catch (PochtaShipmentException $exception) {
            $this->assertStringContainsString('Нарушение доступа', $exception->getMessage());
        }
        $this->assertNotNull(PochtaShipment::find($kept->id));
    }

    // ------------------------------------------------------------------ партии

    public function test_batch_that_splits_in_two_reads_back_every_barcode_and_batch(): void
    {
        $courier = $this->created($this->order(), 801, 'ONLINE_COURIER');
        $office = $this->created($this->order('russian_post_office'), 802, 'ONLINE_PARCEL');
        Http::fake([
            '*/1.0/user/shipment*' => Http::response([
                'batches' => [
                    ['batch-name' => '5001', 'batch-status' => 'CREATED', 'mail-type' => 'ONLINE_COURIER', 'mail-category' => 'WITH_DECLARED_VALUE', 'shipment-count' => 1],
                    ['batch-name' => '5002', 'batch-status' => 'CREATED', 'mail-type' => 'ONLINE_PARCEL', 'mail-category' => 'WITH_DECLARED_VALUE', 'shipment-count' => 1],
                ],
                'result-ids' => [801, 802],
            ]),
            '*/1.0/shipment/801' => Http::response(['id' => 801, 'barcode' => '80000000000801', 'batch-name' => '5001']),
            '*/1.0/shipment/802' => Http::response(['id' => 802, 'barcode' => '80000000000802', 'batch-name' => '5002']),
        ]);

        $result = $this->service()->createBatch([$courier->id, $office->id], self::FUTURE, 3);

        $this->assertSame(2, $result['moved']);
        $this->assertCount(2, $result['batches']);
        $this->assertSame(['5001', '5002'], PochtaBatch::orderBy('name')->pluck('name')->all());

        $courier->refresh();
        $office->refresh();
        $this->assertSame('in_batch', $courier->state);
        $this->assertSame('5001', $courier->batch_name);
        $this->assertSame('80000000000801', $courier->barcode, 'ШПИ берётся из чтения отправления после партии, а не из ответа создания.');
        $this->assertSame('5002', $office->batch_name);

        $request = collect(Http::recorded())->map(fn ($pair) => $pair[0])->first(fn (Request $request) => str_contains($request->url(), '/1.0/user/shipment'));
        $this->assertSame('POST', $request->method());
        $this->assertSame([801, 802], $request->data());
        $this->assertStringContainsString('sending-date='.self::FUTURE, $request->url());
        $this->assertStringNotContainsStringIgnoringCase('balance', $request->url(), 'Онлайн-баланс не используем.');
    }

    public function test_batch_does_not_ship_the_order_or_publish_the_track_yet(): void
    {
        $order = $this->order();
        $shipment = $this->created($order, 810);
        Http::fake([
            '*/1.0/user/shipment*' => Http::response(['batches' => [['batch-name' => '6001', 'batch-status' => 'CREATED']], 'result-ids' => [810]]),
            '*/1.0/shipment/810' => Http::response(['barcode' => '80000000000810', 'batch-name' => '6001']),
        ]);

        $this->service()->createBatch([$shipment->id]);

        $order->refresh();
        $this->assertSame(OrderStatus::PROCESSING, $order->status);
        $this->assertNull($order->customerTrackingNumber(), 'Посылка ещё у нас: клиенту трек не показываем.');
        Bus::assertNotDispatched(PushOrderTracksToMoySkladJob::class);
    }

    public function test_partially_rejected_batch_keeps_the_rejected_shipment_in_new_with_the_reason(): void
    {
        $first = $this->created($this->order(), 820);
        $second = $this->created($this->order(), 821);
        Http::fake([
            '*/1.0/user/shipment*' => Http::response([
                'batches' => [['batch-name' => '7001', 'batch-status' => 'CREATED']],
                'result-ids' => [820],
                'errors' => [['error-code' => 'ILLEGAL_POSTCODE', 'position' => 1]],
            ]),
            '*/1.0/shipment/820' => Http::response(['barcode' => '80000000000820', 'batch-name' => '7001']),
        ]);

        $result = $this->service()->createBatch([$first->id, $second->id]);

        $this->assertSame(1, $result['moved']);
        $this->assertSame('in_batch', $first->refresh()->state);
        $this->assertSame('created', $second->refresh()->state);
        $this->assertStringContainsString('Индекс приемного почтового отделения в настройках и в партии отличаются', (string) $second->last_error);
    }

    public function test_batch_refused_by_pochta_changes_nothing(): void
    {
        $shipment = $this->created($this->order(), 830);
        Http::fake(['*/1.0/user/shipment*' => Http::response(['errors' => [['error-code' => 'READONLY_STATE', 'position' => 0]]])]);

        try {
            $this->service()->createBatch([$shipment->id]);
            $this->fail();
        } catch (PochtaShipmentException $exception) {
            $this->assertStringContainsString('Изменения в партии недопустимы', $exception->getMessage());
        }

        $this->assertSame('created', $shipment->refresh()->state);
        $this->assertSame(0, PochtaBatch::count());
    }

    public function test_batch_is_refused_for_shipments_already_in_a_batch_and_for_a_past_date(): void
    {
        $shipment = $this->created($this->order(), 840);
        $inBatch = $this->created($this->order(), 841);
        $inBatch->update(['state' => 'in_batch', 'batch_name' => '8001']);

        foreach ([[[$inBatch->id], null], [[$shipment->id], '2020-01-01']] as [$ids, $date]) {
            try {
                $this->service()->createBatch($ids, $date);
                $this->fail();
            } catch (PochtaShipmentException) {
                $this->addToAssertionCount(1);
            }
        }

        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------ приём партии: трек и «Отгружен»

    private function batchWithShipment(array $orderExtra = [], string $barcode = '80000000000901'): array
    {
        $order = $this->order('russian_post_courier', $orderExtra);
        $order->forceFill(['moysklad_order_uuid' => 'ms-uuid-1'])->saveQuietly();
        $shipment = $this->created($order, 901);
        $shipment->update(['state' => 'in_batch', 'batch_name' => '9001', 'barcode' => $barcode]);
        $batch = PochtaBatch::create(['name' => '9001', 'status' => 'CREATED', 'shipments_count' => 1]);

        return [$order->fresh(), $shipment->fresh(), $batch];
    }

    public function test_accepted_batch_gives_the_order_a_track_and_ships_it(): void
    {
        [$order, $shipment, $batch] = $this->batchWithShipment();
        Http::fake(['*/1.0/batch/9001' => Http::response(['batch-name' => '9001', 'batch-status' => 'ACCEPTED', 'shipment-count' => 1])]);

        $this->service()->syncBatch($batch);

        $order->refresh();
        $this->assertSame('ACCEPTED', $batch->refresh()->status);
        $this->assertSame('shipped', $shipment->refresh()->state);
        $this->assertSame('80000000000901', $order->legacy_meta['russian_post_tracking_number']);
        $this->assertSame('80000000000901', $order->customerTrackingNumber());
        $this->assertSame(OrderStatus::SHIPPED, $order->status);
        Bus::assertDispatched(PushOrderTracksToMoySkladJob::class, fn ($job) => $job->orderId === $order->id);
    }

    public function test_track_is_written_without_a_full_moysklad_push(): void
    {
        // Заказ уже «Отгружен» (менеджер перевёл вручную): остаётся только трек, а полная выгрузка не нужна.
        [$order, , $batch] = $this->batchWithShipment(['status' => 'shipped']);
        Http::fake(['*/1.0/batch/9001' => Http::response(['batch-status' => 'SENT'])]);

        $this->service()->syncBatch($batch);

        $this->assertSame('80000000000901', $order->fresh()->legacy_meta['russian_post_tracking_number']);
        Bus::assertDispatched(PushOrderTracksToMoySkladJob::class);
        Bus::assertNotDispatched(SyncOrderToMoySkladJob::class);
    }

    public function test_batch_not_accepted_yet_changes_nothing_on_the_order(): void
    {
        [$order, $shipment, $batch] = $this->batchWithShipment();
        Http::fake(['*/1.0/batch/9001' => Http::response(['batch-status' => 'CREATED', 'shipment-count' => 1])]);

        $this->service()->syncBatch($batch);

        $this->assertSame('in_batch', $shipment->refresh()->state);
        $this->assertSame(OrderStatus::PROCESSING, $order->fresh()->status);
        $this->assertNull($order->fresh()->customerTrackingNumber());
        Bus::assertNotDispatched(PushOrderTracksToMoySkladJob::class);
    }

    public function test_a_different_track_typed_by_a_manager_is_not_overwritten(): void
    {
        [$order, $shipment, $batch] = $this->batchWithShipment(['legacy_meta' => ['russian_post_tracking_number' => 'RR123456789RU']]);
        Http::fake(['*/1.0/batch/9001' => Http::response(['batch-status' => 'ACCEPTED'])]);

        $this->service()->syncBatch($batch);

        $this->assertSame('RR123456789RU', $order->fresh()->legacy_meta['russian_post_tracking_number']);
        $this->assertStringContainsString('другой трек', (string) $shipment->refresh()->last_error);
        Bus::assertNotDispatched(PushOrderTracksToMoySkladJob::class);
    }

    public function test_second_sync_is_idempotent(): void
    {
        [$order, , $batch] = $this->batchWithShipment();
        Http::fake(['*/1.0/batch/9001' => Http::response(['batch-status' => 'ACCEPTED'])]);

        $this->service()->syncBatch($batch);
        $this->service()->syncBatch($batch->fresh());

        Bus::assertDispatchedTimes(PushOrderTracksToMoySkladJob::class, 1);
        $this->assertSame(OrderStatus::SHIPPED, $order->fresh()->status);
    }

    public function test_missing_barcode_is_read_from_pochta_before_shipping(): void
    {
        [$order, $shipment, $batch] = $this->batchWithShipment([], '');
        $shipment->update(['barcode' => null]);
        Http::fake([
            '*/1.0/batch/9001' => Http::response(['batch-status' => 'ACCEPTED']),
            '*/1.0/shipment/901' => Http::response(['barcode' => '80000000000999', 'batch-name' => '9001']),
        ]);

        $this->service()->syncBatch($batch);

        $this->assertSame('80000000000999', $order->fresh()->legacy_meta['russian_post_tracking_number']);
    }

    public function test_missing_batch_is_reported_and_orders_are_left_alone(): void
    {
        [$order, $shipment, $batch] = $this->batchWithShipment();
        Http::fake(['*/1.0/batch/9001' => Http::response(['desc' => 'not found'], 404)]);

        $this->service()->syncBatch($batch);

        $this->assertSame('Партия не найдена в Почте России.', $batch->refresh()->last_error);
        $this->assertSame('in_batch', $shipment->refresh()->state);
        $this->assertSame(OrderStatus::PROCESSING, $order->fresh()->status);
    }

    public function test_sync_command_asks_pochta_only_when_there_are_open_batches(): void
    {
        $this->artisan('pochta:sync-batches')->assertSuccessful();
        Http::assertNothingSent();

        $this->batchWithShipment();
        Http::fake(['*/1.0/batch/9001' => Http::response(['batch-status' => 'CREATED'])]);

        $this->artisan('pochta:sync-batches')->assertSuccessful();
        Http::assertSentCount(1);
    }

    // ------------------------------------------------------------------ дата, электронная Ф103, документы

    public function test_sending_date_can_be_changed_until_the_batch_is_accepted(): void
    {
        Http::fake(['*/1.0/batch/9001/sending/*' => Http::response([])]);
        $batch = PochtaBatch::create(['name' => '9001', 'status' => 'CREATED']);

        $this->service()->changeSendingDate($batch, '2030-06-20');

        $this->assertSame('2030-06-20', $batch->refresh()->sending_date->toDateString());
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/1.0/batch/9001/sending/2030/6/20'));

        $batch->update(['status' => 'ACCEPTED']);
        $this->expectException(PochtaShipmentException::class);
        $this->service()->changeSendingDate($batch, '2030-06-21');
    }

    public function test_electronic_f103_is_sent_without_the_online_balance(): void
    {
        Http::fake(['*/1.0/batch/9001/checkin*' => Http::response(['f103-sent' => true])]);
        $batch = PochtaBatch::create(['name' => '9001', 'status' => 'CREATED']);

        $this->service()->checkin($batch);

        $this->assertNotNull($batch->refresh()->f103_sent_at);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/1.0/batch/9001/checkin'));
    }

    public function test_electronic_f103_not_confirmed_by_pochta_is_an_error(): void
    {
        Http::fake(['*/1.0/batch/9001/checkin*' => Http::response(['f103-sent' => false])]);
        $batch = PochtaBatch::create(['name' => '9001', 'status' => 'CREATED']);

        try {
            $this->service()->checkin($batch);
            $this->fail();
        } catch (PochtaShipmentException) {
            $this->assertNull($batch->refresh()->f103_sent_at);
        }
    }

    public function test_documents_are_proxied_as_files(): void
    {
        Http::fake([
            '*/1.0/forms/9001/f103pdf' => Http::response('%PDF-1.4 f103', 200, ['Content-Type' => 'application/pdf']),
            '*/1.0/forms/9001/zip-all' => Http::response('PK zip', 200, ['Content-Type' => 'application/zip']),
            '*/1.0/forms/backlog/901/forms*' => Http::response('%PDF-1.4 f7', 200, ['Content-Type' => 'application/pdf']),
        ]);
        $batch = PochtaBatch::create(['name' => '9001', 'status' => 'CREATED']);
        $shipment = $this->created($this->order(), 901);

        $f103 = $this->service()->batchF103($batch);
        $this->assertSame('%PDF-1.4 f103', $f103['body']);
        $this->assertSame('application/pdf', $f103['content_type']);
        $this->assertSame('application/zip', $this->service()->batchPackage($batch)['content_type']);
        $this->assertSame('%PDF-1.4 f7', $this->service()->shipmentForms($shipment, self::FUTURE)['body']);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/1.0/forms/backlog/901/forms') && str_contains($request->url(), 'sending-date='.self::FUTURE));
    }

    public function test_document_failure_is_reported(): void
    {
        Http::fake(['*/1.0/forms/9001/f103pdf' => Http::response('', 404)]);

        $this->expectException(PochtaShipmentException::class);
        $this->service()->batchF103(PochtaBatch::create(['name' => '9001', 'status' => 'CREATED']));
    }

    // ------------------------------------------------------------------ разбор адреса

    public function test_address_is_split_into_parts_by_pochta(): void
    {
        Http::fake(['*/1.0/clean/address' => Http::response([[
            'id' => 'a1', 'index' => '630099', 'region' => 'обл Новосибирская', 'place' => 'г Новосибирск', 'street' => 'ул Ленина',
            'house' => '1', 'room' => '5', 'quality-code' => 'GOOD', 'validation-code' => 'VALIDATED', 'address-type' => 'DEFAULT',
        ]])]);

        $parsed = app(PochtaDeliveryService::class)->parseAddress('Новосибирск', 'Ленина 1 кв 5');

        $this->assertTrue($parsed['ok']);
        $this->assertSame('630099', $parsed['index']);
        $this->assertSame('ул Ленина', $parsed['street']);
        $this->assertSame('1', $parsed['house']);
        $this->assertNull($parsed['building']);
    }

    public function test_address_pochta_is_not_sure_about_is_not_ok(): void
    {
        Http::fake(['*/1.0/clean/address' => Http::response([['id' => 'a1', 'index' => '', 'quality-code' => 'UNDEF_03']])]);

        $this->assertFalse(app(PochtaDeliveryService::class)->parseAddress('Город', 'неизвестное')['ok']);
    }

    // ------------------------------------------------------------------ админка: доступ и ответы

    public function test_admin_endpoints_require_authentication(): void
    {
        $order = $this->order();

        $this->getJson('/api/orders/'.$order->id.'/pochta/shipment')->assertUnauthorized();
        $this->postJson('/api/pochta/batches', [])->assertUnauthorized();
        $this->getJson('/api/pochta/shipments')->assertUnauthorized();
    }

    public function test_order_card_endpoint_returns_the_draft_then_the_shipment(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->creatable();
        $order = $this->order();

        $this->getJson('/api/orders/'.$order->id.'/pochta/shipment')
            ->assertOk()
            ->assertJsonPath('is_pochta', true)
            ->assertJsonPath('shipment', null)
            ->assertJsonPath('draft.mail_type', 'ONLINE_COURIER')
            ->assertJsonPath('draft.shipping_point.index', '188513');

        $this->postJson('/api/orders/'.$order->id.'/pochta/shipment', $this->courierInput())
            ->assertCreated()
            ->assertJsonPath('shipment.state', 'created')
            ->assertJsonPath('shipment.order_num', (string) $order->order_number);
    }

    public function test_order_card_of_a_non_pochta_order_has_no_draft(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $order = $this->order('cdek_pickup');

        $this->getJson('/api/orders/'.$order->id.'/pochta/shipment')
            ->assertOk()
            ->assertJsonPath('is_pochta', false)
            ->assertJsonPath('draft', null);
    }

    public function test_creation_error_is_returned_as_a_readable_422(): void
    {
        Sanctum::actingAs(User::factory()->create());
        Http::fake($this->point());
        $order = $this->order('russian_post_courier', ['payment_status' => 'pending']);

        $this->postJson('/api/orders/'.$order->id.'/pochta/shipment', $this->courierInput())
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Отправление создаётся только после успешной оплаты.');
    }

    public function test_batch_and_f103_actions_need_an_explicit_confirmation(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $shipment = $this->created($this->order(), 950);
        $batch = PochtaBatch::create(['name' => '9501', 'status' => 'CREATED']);

        $this->postJson('/api/pochta/batches', ['shipment_ids' => [$shipment->id]])->assertStatus(422);
        $this->postJson('/api/pochta/batches/9501/checkin', [])->assertStatus(422);

        Http::assertNothingSent();
        $this->assertSame('created', $shipment->refresh()->state);
        $this->assertNull($batch->refresh()->f103_sent_at);
    }

    public function test_pending_list_shows_only_paid_pochta_orders_that_are_not_shipped(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $pending = $this->order();
        $inNew = $this->order('russian_post_office');
        $this->created($inNew, 960, 'ONLINE_PARCEL');
        $unpaid = $this->order('russian_post_courier', ['payment_status' => 'pending']);
        $other = $this->order('cdek_pickup');
        $inBatch = $this->order();
        $this->created($inBatch, 961)->update(['state' => 'in_batch', 'batch_name' => '1']);
        $old = $this->order();
        $old->forceFill(['created_at' => now()->subDays(200)])->saveQuietly();

        $ids = collect($this->getJson('/api/pochta/shipments?tab=pending')->assertOk()->json('rows'))->pluck('order_id');

        $this->assertTrue($ids->contains($pending->id));
        $this->assertTrue($ids->contains($inNew->id), 'Отправление в «Новых» остаётся в списке до формирования партии.');
        foreach ([$unpaid, $other, $inBatch, $old] as $excluded) {
            $this->assertFalse($ids->contains($excluded->id), 'Заказ №'.$excluded->order_number.' в «К отправке» не нужен.');
        }
    }

    public function test_pending_row_carries_the_editable_draft_items_and_payment(): void
    {
        Sanctum::actingAs(User::factory()->create());
        Http::fake($this->point());
        $order = $this->order();
        $inNew = $this->order();
        $this->created($inNew, 962);

        $rows = collect($this->getJson('/api/pochta/shipments?tab=pending&q='.$order->order_number)->assertOk()->json('rows'));

        $this->assertSame([$order->id], $rows->pluck('order_id')->all(), 'Поиск по номеру заказа.');
        $row = $rows->first();
        $this->assertSame('Оплачено', $row['payment_label']);
        $this->assertSame(3000.0, (float) $row['total']);
        $this->assertSame(300.0, (float) $row['delivery_cost']);
        $this->assertEquals([['name' => 'Тестовый товар', 'quantity' => 2, 'price' => 1500.0, 'is_gift' => false]], $row['items']);
        $this->assertSame('Иванов', $row['draft']['recipient']['surname']);
        $this->assertSame('630099', $row['draft']['address']['index']);

        $created = collect($this->getJson('/api/pochta/shipments?tab=pending&q='.$inNew->order_number)->json('rows'))->first();
        $this->assertNull($created['draft']);
        $this->assertSame('created', $created['shipment']['state']);
        // Точка сдачи приходит со списком, даже когда на странице одни созданные отправления.
        $this->getJson('/api/pochta/shipments?tab=pending&q='.$inNew->order_number)->assertJsonPath('shipping_point.index', '188513');
    }

    public function test_row_tariff_is_counted_from_the_edited_weight_and_index(): void
    {
        Sanctum::actingAs(User::factory()->create());
        Http::fake(['*/1.0/tariff' => Http::response(['total-rate' => 40000, 'total-vat' => 8000, 'delivery-time' => ['max-days' => 4, 'min-days' => 2]])]);
        $order = $this->order();

        $this->postJson("/api/orders/{$order->id}/pochta/tariff", ['mail_type' => 'ONLINE_COURIER', 'mass' => 900, 'declared_value' => 3000, 'index' => '630099'])
            ->assertOk()
            ->assertJsonPath('tariff.price', 480)
            ->assertJsonPath('tariff.period', ['min' => 2, 'max' => 4]);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/1.0/tariff')
            && $request['mass'] === 900 && $request['index-to'] === '630099');
        $this->assertEmpty($this->sentBodies('PUT', '/2.0/user/backlog'));
    }

    public function test_row_tariff_rejects_a_bad_index_type_or_a_non_pochta_order(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $order = $this->order();

        $this->postJson("/api/orders/{$order->id}/pochta/tariff", ['mail_type' => 'ONLINE_COURIER', 'mass' => 400, 'index' => '6300'])
            ->assertStatus(422)->assertJsonPath('message', 'Для расчёта нужен шестизначный индекс получателя.');
        $this->postJson("/api/orders/{$order->id}/pochta/tariff", ['mail_type' => 'SMALL_PACKET', 'mass' => 400, 'index' => '630099'])
            ->assertStatus(422)->assertJsonPath('message', 'Вид отправления не подходит для способа доставки.');
        $this->postJson("/api/orders/{$this->order('cdek_pickup')->id}/pochta/tariff", ['mail_type' => 'ONLINE_COURIER', 'mass' => 400, 'index' => '630099'])
            ->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_shipped_tab_and_batches_tab_list_batched_shipments(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $order = $this->order();
        $this->created($order, 970)->update(['state' => 'in_batch', 'batch_name' => '9701', 'barcode' => '80000000009701']);
        PochtaBatch::create(['name' => '9701', 'status' => 'CREATED', 'shipments_count' => 1, 'sending_date' => self::FUTURE]);

        $rows = collect($this->getJson('/api/pochta/shipments?tab=shipped')->assertOk()->json('rows'));
        $this->assertSame('80000000009701', $rows->firstWhere('order_id', $order->id)['barcode']);

        $batches = collect($this->getJson('/api/pochta/batches')->assertOk()->json('rows'));
        $batch = $batches->firstWhere('name', '9701');
        $this->assertSame('CREATED', $batch['status']);
        $this->assertSame('80000000009701', $batch['shipments'][0]['barcode']);
    }

    // ------------------------------------------------------------------ найдено на живой проверке 8 декабря

    public function test_documents_before_the_electronic_f103_explain_why(): void
    {
        Http::fake(['*/1.0/forms/9001/zip-all' => Http::response(['code' => '1013', 'desc' => 'Не выполнена операция "checkin".', 'sub-code' => 'EMPTY_LIST_NUMBER'], 400)]);

        try {
            $this->service()->batchPackage(PochtaBatch::create(['name' => '9001', 'status' => 'CREATED']));
            $this->fail();
        } catch (PochtaShipmentException $exception) {
            $this->assertStringStartsWith('Ф103 и документы партии Почта выдаёт только после электронной Ф103.', $exception->getMessage());
        }
    }

    public function test_electronic_f103_refused_without_online_balance_says_what_to_do(): void
    {
        Http::fake(['*/1.0/batch/9001/checkin*' => Http::response(['error-code' => 'OFFLINE_BALANCE_FORBIDDEN', 'f103-sent' => false])]);
        $batch = PochtaBatch::create(['name' => '9001', 'status' => 'CREATED']);

        try {
            $this->service()->checkin($batch);
            $this->fail();
        } catch (PochtaShipmentException $exception) {
            $this->assertStringContainsString('только с оплатой с онлайн-баланса', $exception->getMessage());
        }
        $this->assertNull($batch->refresh()->f103_sent_at);
        Http::assertSent(fn (Request $request) => ! str_contains($request->url(), 'nline') && ! str_contains($request->body(), 'nline'));
    }

    public function test_batch_is_returned_to_new_and_the_empty_batch_is_removed(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $first = $this->created($this->order(), 2001);
        $second = $this->created($this->order(), 2002);
        foreach ([$first, $second] as $shipment) {
            $shipment->update(['state' => 'in_batch', 'batch_name' => '1014', 'barcode' => '8020712894'.$shipment->backlog_id]);
        }
        PochtaBatch::create(['name' => '1014', 'status' => 'CREATED', 'shipments_count' => 2]);
        Http::fake([
            '*/1.0/user/backlog' => Http::response(['result-ids' => [2001, 2002]]),
            '*/1.0/batch/1014' => Http::response([], 404),
        ]);

        $batch = collect($this->getJson('/api/pochta/batches')->json('rows'))->firstWhere('name', '1014');
        $this->assertTrue($batch['returnable']);
        $this->postJson('/api/pochta/batches/1014/return', [])->assertStatus(422);
        $this->postJson('/api/pochta/batches/1014/return', ['confirm' => true])
            ->assertOk()
            ->assertJsonPath('batch', null)
            ->assertJsonPath('message', 'Вернули в «Новые»: 2. Пустую партию Почта удалила.');

        $this->assertSame([['2001', '2002']], $this->sentBodies('POST', '/1.0/user/backlog'));
        foreach ([$first, $second] as $shipment) {
            $shipment->refresh();
            // Снова в «Новых»: можно удалить или собрать в партию заново; ШПИ Почта оставляет.
            $this->assertSame(['created', null, '8020712894'.$shipment->backlog_id], [$shipment->state, $shipment->batch_name, $shipment->barcode]);
            $this->assertTrue($shipment->isDeletable());
        }
        $this->assertNull(PochtaBatch::where('name', '1014')->first());
    }

    public function test_partly_returned_batch_keeps_the_rest_with_the_reason(): void
    {
        $kept = $this->created($this->order(), 2011);
        $back = $this->created($this->order(), 2012);
        foreach ([$kept, $back] as $shipment) {
            $shipment->update(['state' => 'in_batch', 'batch_name' => '1020']);
        }
        $batch = PochtaBatch::create(['name' => '1020', 'status' => 'CREATED', 'shipments_count' => 2]);
        Http::fake([
            '*/1.0/user/backlog' => Http::response(['result-ids' => [2012], 'errors' => [['error-code' => 'READONLY_STATE', 'position' => 0]]]),
            '*/1.0/batch/1020' => Http::response(['batch-name' => '1020', 'batch-status' => 'CREATED', 'shipment-count' => 1]),
            '*/1.0/shipment/2011' => Http::response(['id' => 2011, 'barcode' => '80207128942011', 'batch-name' => '1020']),
        ]);

        $result = $this->service()->returnToBacklog($batch);

        $this->assertSame(1, $result['returned']);
        $this->assertSame(1, $result['batch']->shipments_count);
        $this->assertSame(['in_batch', 'Изменения в партии недопустимы'], [$kept->refresh()->state, $kept->last_error]);
        $this->assertSame('created', $back->refresh()->state);
    }

    public function test_batch_already_being_accepted_is_not_returned_and_pochta_is_not_asked(): void
    {
        $shipment = $this->created($this->order(), 2021);
        $shipment->update(['state' => 'in_batch', 'batch_name' => '1030']);
        $batch = PochtaBatch::create(['name' => '1030', 'status' => 'FROZEN']);

        try {
            $this->service()->returnToBacklog($batch);
            $this->fail();
        } catch (PochtaShipmentException $exception) {
            $this->assertSame(409, $exception->status);
        }

        Http::assertNothingSent();
        $this->assertSame('in_batch', $shipment->refresh()->state);
    }

    // ------------------------------------------------------------------ виды, отметки, «убрать из списка»

    public function test_manager_gets_parcel_and_ems_while_checkout_keeps_the_online_types(): void
    {
        Http::fake($this->point() + ['*/1.0/tariff' => Http::response(['total-rate' => 40000, 'total-vat' => 0, 'delivery-time' => ['max-days' => 4]]), '*/1.0/clean/address' => Http::response([['index' => '630099', 'quality-code' => 'GOOD', 'validation-code' => 'VALIDATED']])]);

        foreach (['russian_post_office' => 'ONLINE_PARCEL', 'russian_post_courier' => 'ONLINE_COURIER'] as $code => $online) {
            $draft = $this->service()->draft($this->order($code));
            $active = array_values(array_filter($draft['products'], fn (array $type) => $type['disabled'] === null));
            $this->assertSame(['ONLINE_COURIER', 'POSTAMAT', 'ONLINE_PARCEL', 'ECOM_MARKETPLACE', 'POSTAL_PARCEL', 'EMS'], array_column($active, 'mail_type'));
            $this->assertSame($online, $draft['mail_type'], 'По умолчанию остаётся вид, выбранный покупателем.');

            $checkout = app(PochtaDeliveryService::class)->calculateTariffs($code, ['index' => '630099', 'city' => 'Новосибирск', 'address' => 'Ленина, 1'], [['weight' => 80, 'quantity' => 1, 'price' => 1500]]);
            $this->assertSame([$online], array_column($checkout, 'tariff_code'), 'На сайте покупателю новые виды не показываются.');
        }
    }

    public function test_chosen_type_and_options_go_to_pochta(): void
    {
        $this->creatable();

        $this->service()->create($this->order(), $this->courierInput(['mail_type' => 'POSTAL_PARCEL', 'options' => ['sms', 'fragile', 'completeness', 'no_return', 'easy_return']]));

        $payload = $this->sentBodies('PUT', '/2.0/user/backlog')[0][0];
        $this->assertSame(['POSTAL_PARCEL', 'WITH_DECLARED_VALUE'], [$payload['mail-type'], $payload['mail-category']]);
        $this->assertSame([1, true, true, true, true], [$payload['sms-notice-recipient'], $payload['fragile'], $payload['completeness-checking'], $payload['no-return'], $payload['easy-return']]);
        foreach (['payment', 'compulsory-payment', 'payment-method'] as $money) {
            $this->assertArrayNotHasKey($money, $payload);
        }
    }

    public function test_option_not_supported_by_the_type_is_refused_before_pochta_is_asked(): void
    {
        $this->creatable();

        try {
            $this->service()->create($this->order(), $this->courierInput(['options' => ['fragile']]));
            $this->fail();
        } catch (PochtaShipmentException $exception) {
            $this->assertStringContainsString('отметки подходят для «Курьер»', $exception->getMessage());
        }
        $this->assertEmpty($this->sentBodies('PUT', '/2.0/user/backlog'));
    }

    public function test_row_tariff_includes_the_options(): void
    {
        Sanctum::actingAs(User::factory()->create());
        Http::fake(['*/1.0/tariff' => Http::response(['total-rate' => 40000, 'total-vat' => 0])]);
        $order = $this->order();

        $this->postJson("/api/orders/{$order->id}/pochta/tariff", ['mail_type' => 'POSTAL_PARCEL', 'mass' => 400, 'index' => '630099', 'options' => ['sms', 'fragile']])->assertOk();

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/1.0/tariff')
            && $request['mail-type'] === 'POSTAL_PARCEL' && $request['sms-notice-recipient'] === 1 && $request['fragile'] === true);
        $this->postJson("/api/orders/{$order->id}/pochta/tariff", ['mail_type' => 'EMS', 'mass' => 400, 'index' => '630099', 'options' => ['cod']])->assertStatus(422);
    }

    public function test_hidden_order_leaves_the_list_and_can_be_restored(): void
    {
        Sanctum::actingAs(User::factory()->create());
        Http::fake($this->point());
        $order = $this->order();
        $inNew = $this->order();
        $this->created($inNew, 3001);
        $ids = fn () => collect($this->getJson('/api/pochta/shipments?tab=pending')->assertOk()->json('rows'))->pluck('order_id');

        $this->postJson('/api/pochta/hidden', ['order_ids' => [$order->id, $inNew->id]])
            ->assertOk()
            ->assertJsonPath('hidden', [$order->id]);
        $this->assertFalse($ids()->contains($order->id));
        $this->assertTrue($ids()->contains($inNew->id), 'Заказ с отправлением в Почте убрать нельзя.');
        $hidden = collect($this->getJson('/api/pochta/shipments?tab=deleted')->json('hidden'));
        $this->assertSame([$order->id], $hidden->pluck('order_id')->intersect([$order->id, $inNew->id])->values()->all());
        $this->assertSame('processing', $order->refresh()->status->value);

        $this->deleteJson("/api/pochta/hidden/{$order->id}")->assertOk();
        $this->assertTrue($ids()->contains($order->id));
    }

    public function test_creating_a_shipment_for_a_hidden_order_shows_it_again(): void
    {
        $this->creatable();
        $order = $this->order();
        \App\Models\PochtaHiddenOrder::create(['order_id' => $order->id]);

        $this->service()->create($order, $this->courierInput());

        $this->assertFalse(\App\Models\PochtaHiddenOrder::where('order_id', $order->id)->exists());
    }

    // ------------------------------------------------------------------ типы отправления (1 января 2027)

    /** Точка сдачи, к которой Почта подключила все виды, кроме ЕКОМ Маркетплейс: как в кабинете магазина. */
    private function pointWithTypes(): array
    {
        return ['*/1.0/user-shipping-points' => Http::response([[
            'enabled' => true, 'operator-postcode' => '188513', 'ops-address' => 'Разбегаево',
            'available-mail-types' => ['ONLINE_PARCEL', 'ONLINE_COURIER', 'POSTAL_PARCEL', 'EMS', 'SMALL_PACKET'],
        ]])];
    }

    public function test_every_order_sees_one_list_of_types_with_the_unsuitable_ones_disabled(): void
    {
        Http::fake($this->pointWithTypes());
        $names = ['Курьер', 'Постамат', 'Доставка в отделение почты', 'Международный EMS', 'Международный отделение',
            'Международный отделение, мелкий пакет', 'ЕКОМ Маркетплейс', 'Посылка', 'EMS по России'];

        $russia = collect($this->service()->draft($this->order())['products']);
        $this->assertSame($names, $russia->pluck('name')->all());
        $this->assertSame(['Курьер', 'Постамат', 'Доставка в отделение почты', 'Посылка', 'EMS по России'], $russia->whereNull('disabled')->pluck('name')->values()->all());
        $this->assertSame('только за границу', $russia->firstWhere('name', 'Международный EMS')['disabled']);
        $this->assertSame('не подключён Почтой для точки сдачи 188513', $russia->firstWhere('name', 'ЕКОМ Маркетплейс')['disabled']);

        $draft = $this->service()->draft($this->order('international_courier', address: ['country' => 'Молдова']));
        $abroad = collect($draft['products']);
        $this->assertSame($names, $abroad->pluck('name')->all());
        $this->assertSame(['Международный EMS', 'Международный отделение', 'Международный отделение, мелкий пакет'], $abroad->whereNull('disabled')->pluck('name')->values()->all());
        $this->assertSame('EMS_INTL', $draft['mail_type']);
        $this->assertSame('только по России', $abroad->firstWhere('name', 'Курьер')['disabled']);
    }

    public function test_postamat_shipment_carries_the_locker_and_its_size(): void
    {
        $this->creatable();

        $this->service()->create($this->order(), $this->courierInput([
            'mail_type' => 'POSTAMAT', 'dimension_type' => 'M', 'options' => ['sms'], 'address' => ['index' => '990514'],
        ]));

        $payload = $this->sentBodies('PUT', '/2.0/user/backlog')[0][0];
        $this->assertSame(['ONLINE_PARCEL', 'COMBINED_WITH_DECLARED_VALUE', 'DEMAND'], [$payload['mail-type'], $payload['mail-category'], $payload['address-type-to']]);
        $this->assertSame(['delivery-point-index' => '990514'], $payload['ecom-data']);
        $this->assertSame([990514, 'M', 1], [$payload['index-to'], $payload['dimension-type'], $payload['sms-notice-recipient']]);
        // Улица и дом из заказа к почтомату не относятся.
        $this->assertArrayNotHasKey('street-to', $payload);
        $this->assertArrayNotHasKey('house-to', $payload);
    }

    public function test_postamat_must_be_chosen_first(): void
    {
        $this->creatable();

        try {
            $this->service()->create($this->order(), $this->courierInput(['mail_type' => 'POSTAMAT', 'address' => ['index' => '']]));
            $this->fail();
        } catch (PochtaShipmentException $exception) {
            $this->assertStringContainsString('Выберите постамат', $exception->getMessage());
        }
        $this->assertEmpty($this->sentBodies('PUT', '/2.0/user/backlog'));
    }

    public function test_courier_order_can_be_sent_to_the_post_office_and_back(): void
    {
        $this->creatable();
        $this->service()->create($this->order(), $this->courierInput(['mail_type' => 'ONLINE_PARCEL']));
        $this->service()->create($this->order('russian_post_office'), $this->courierInput(['mail_type' => 'ONLINE_COURIER']));

        [$office, $courier] = array_column($this->sentBodies('PUT', '/2.0/user/backlog'), 0);
        $this->assertSame(['ONLINE_PARCEL', 'WITH_DECLARED_VALUE', 'DEMAND'], [$office['mail-type'], $office['mail-category'], $office['address-type-to']]);
        $this->assertArrayNotHasKey('street-to', $office);
        $this->assertSame(['ONLINE_COURIER', 'DEFAULT', 'Ленина'], [$courier['mail-type'], $courier['address-type-to'], $courier['street-to']]);
    }

    public function test_type_not_connected_to_the_shipping_point_is_refused_without_asking_pochta(): void
    {
        Http::fake($this->pointWithTypes() + ['*/1.0/backlog/search*' => Http::response([])]);

        try {
            $this->service()->create($this->order(), $this->courierInput(['mail_type' => 'ECOM_MARKETPLACE']));
            $this->fail();
        } catch (PochtaShipmentException $exception) {
            $this->assertStringContainsString('не подключён Почтой', $exception->getMessage());
        }
        $this->assertEmpty($this->sentBodies('PUT', '/2.0/user/backlog'));
    }

    public function test_international_parcel_can_be_chosen_for_an_ems_order(): void
    {
        $this->creatable();

        $this->service()->create($this->order('international_courier', address: ['country' => 'Германия']), $this->internationalInput(['mail_type' => 'POSTAL_PARCEL_INTL']));

        $payload = $this->sentBodies('PUT', '/2.0/user/backlog')[0][0];
        $this->assertSame(['POSTAL_PARCEL', 'ORDINARY'], [$payload['mail-type'], $payload['mail-category']]);
        $this->assertArrayNotHasKey('with-goods', $payload);
    }

    public function test_row_tariff_for_a_postamat_uses_the_combined_category(): void
    {
        Sanctum::actingAs(User::factory()->create());
        Http::fake(['*/1.0/tariff' => Http::response(['total-rate' => 37400, 'total-vat' => 8228])]);
        $order = $this->order();

        $this->postJson("/api/orders/{$order->id}/pochta/tariff", ['mail_type' => 'POSTAMAT', 'mass' => 400, 'declared_value' => 1500, 'index' => '990514'])
            ->assertOk()->assertJsonPath('tariff.price', 457);
        Http::assertSent(fn (Request $request) => $request['mail-type'] === 'ONLINE_PARCEL' && $request['mail-category'] === 'COMBINED_WITH_DECLARED_VALUE' && $request['index-to'] === '990514');

        $this->postJson("/api/orders/{$order->id}/pochta/tariff", ['mail_type' => 'POSTAMAT', 'mass' => 400])
            ->assertStatus(422)->assertJsonPath('message', 'Выберите постамат: нажмите карандаш у получателя.');
    }

    public function test_postamats_near_the_address_are_listed_from_the_nearest(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->mock(\App\Services\Delivery\YandexDeliveryService::class)->shouldReceive('geocode')->with('Москва, Сретенка 1')->once()->andReturn([37.63, 55.77]);
        $object = fn (string $index, string $type, int $distance) => ['postal-code' => $index, 'type-code' => $type, 'address-source' => 'Сретенский б-р, 5',
            'settlement' => 'Москва', 'region' => 'Москва', 'latitude' => 55.7, 'longitude' => 37.6, 'distance' => $distance];
        Http::fake(['*/postoffice/1.0/nearby*' => Http::response([$object('990514', 'ПОЧТОМАТ', 300), $object('101000', 'ГОПС', 400), $object('990600', 'ПОЧТОМАТ', 900)])]);
        $order = $this->order();

        $rows = $this->getJson("/api/orders/{$order->id}/pochta/postamats?near=".urlencode('Москва, Сретенка 1'))->assertOk()->json('postamats');

        $this->assertSame(['990514', '990600'], array_column($rows, 'code'));
        $this->assertSame(['Москва', 0.3], [$rows[0]['city'], $rows[0]['distance_km']]);
    }

    public function test_locker_size_is_the_smallest_that_fits_in_any_orientation(): void
    {
        $size = fn (float ...$sides) => PochtaDeliveryService::lockerSize(['length' => $sides[0], 'width' => $sides[1], 'height' => $sides[2]]);

        $this->assertSame(['S', 'S', 'M', 'L', 'XL', null], [$size(26, 17, 8), $size(8, 26, 17), $size(30, 20, 15), $size(26, 21, 4), $size(50, 20, 20), $size(60, 10, 10)]);
    }

    public function test_created_rows_are_named_as_in_the_list(): void
    {
        $service = app(PochtaDeliveryService::class);

        $this->assertSame('Постамат', $service->shipmentTypeName('ONLINE_PARCEL', 'COMBINED_WITH_DECLARED_VALUE'));
        $this->assertSame('Доставка в отделение почты', $service->shipmentTypeName('ONLINE_PARCEL', 'WITH_DECLARED_VALUE'));
        $this->assertSame('Международный EMS', $service->shipmentTypeName('EMS', 'ORDINARY', true));
        $this->assertSame('EMS по России', $service->shipmentTypeName('EMS', 'WITH_DECLARED_VALUE'));
        $this->assertSame('LETTER', $service->shipmentTypeName('LETTER', 'SIMPLE'));
    }

    // ------------------------------------------------------------------ статусы и трек из кабинета, цена и срок (1 января 2027)

    /** Отправление в партии, как его отдаёт GET /1.0/shipment/{id}. */
    private function remote(int $id, array $info): void
    {
        Http::fake(['*/1.0/shipment/'.$id => Http::response($info + ['id' => $id, 'barcode' => '80200000000'.$id, 'batch-name' => '5'.$id, 'batch-status' => 'CREATED', 'mail-type' => 'ONLINE_COURIER'])]);
    }

    public function test_batch_formed_in_the_pochta_cabinet_comes_back_to_the_admin(): void
    {
        $order = $this->order();
        $shipment = $this->created($order, 101);
        $this->assertSame('new', $shipment->fresh()->post_status);
        $this->remote(101, []);

        $this->service()->syncShipment($shipment);

        $shipment->refresh();
        $this->assertSame(['in_batch', 'to_handover', '5101', '80200000000101'], [$shipment->state, $shipment->post_status, $shipment->batch_name, $shipment->barcode]);
        $this->assertSame('CREATED', PochtaBatch::where('name', '5101')->value('status'));
        $this->assertSame(OrderStatus::PROCESSING, $order->fresh()->status);
        $this->assertTrue($order->history()->where('description', 'like', '%«К сдаче». Трек 80200000000101%')->exists());
    }

    public function test_batch_handed_over_in_the_cabinet_gives_the_order_its_track_and_ships_it(): void
    {
        $order = $this->order();
        $shipment = $this->created($order, 102);
        $this->remote(102, ['batch-status' => 'SENT', 'human-operation-name' => 'Покинуло место приёма', 'last-oper-type' => 'PROCESSING', 'last-oper-attr' => 'LEFT_ACCEPTANCE', 'last-oper-date' => '2026-12-30T10:00:00.000Z']);

        $this->service()->syncShipment($shipment);

        $this->assertSame(['shipped', 'in_transit', 'Покинуло место приёма'], [$shipment->refresh()->state, $shipment->post_status, $shipment->post_operation]);
        $this->assertSame(OrderStatus::SHIPPED, $order->fresh()->status);
        $this->assertSame('80200000000102', $order->fresh()->legacy_meta['russian_post_tracking_number']);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: bool}> */
    public static function cabinetSections(): array
    {
        $sent = ['batch-status' => 'SENT'];

        return [
            'декларирование' => [['customs-declaration' => ['status' => 'IN_PROGRESS']], 'declaring', false],
            'декларация отклонена' => [['customs-declaration' => ['status' => 'REJECTED']], 'declaring', false],
            'декларация не отправлялась' => [['customs-declaration' => ['status' => 'NEW']], 'to_handover', false],
            'принимают в отделении' => [['batch-status' => 'FROZEN'], 'to_handover', false],
            'только номер зарегистрирован' => [['last-oper-type' => 'REGISTERING', 'last-oper-attr' => 'ID_ASSIGNED', 'human-operation-name' => 'Присвоен трек-номер'], 'to_handover', false],
            'в пути' => [$sent + ['last-oper-type' => 'PROCESSING', 'human-operation-name' => 'Сортировка'], 'in_transit', false],
            'неудачная попытка' => [$sent + ['last-oper-type' => 'TRYING', 'human-operation-name' => 'Неудачная попытка вручения'], 'in_transit', false],
            'возврат' => [$sent + ['last-oper-type' => 'RETURNING', 'human-operation-name' => 'Возврат отправителю'], 'returning', false],
            'вернулось' => [$sent + ['last-oper-type' => 'GIVING', 'last-oper-attr' => 'GIVING_SENDER', 'human-operation-name' => 'Получено отправителем'], 'returning', true],
            'вернулось, другой код' => [$sent + ['last-oper-type' => 'ACCEPTING', 'last-oper-attr' => 'FOREIGN_ACCEPTING', 'human-operation-name' => 'Получено отправителем'], 'returning', true],
            'вручено' => [$sent + ['last-oper-type' => 'GIVING', 'last-oper-attr' => 'GIVING_RECIPIENT', 'human-operation-name' => 'Получено адресатом'], 'delivered', true],
            'вручено, другой код' => [$sent + ['last-oper-type' => 'ACCEPTING', 'last-oper-attr' => 'FOREIGN_ACCEPTING', 'human-operation-name' => 'Получено'], 'delivered', true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cabinetSections')]
    public function test_status_matches_the_section_of_the_pochta_cabinet(array $info, string $status, bool $finished): void
    {
        $shipment = $this->created($this->order(), 103);
        $this->remote(103, $info);

        $this->service()->syncShipment($shipment);

        $this->assertSame([$status, $finished], [$shipment->refresh()->post_status, $shipment->tracking_finished_at !== null]);
    }

    public function test_return_stays_a_return_on_its_way_back(): void
    {
        $shipment = $this->created($this->order(), 104);
        $shipment->update(['state' => 'shipped', 'post_status' => 'returning', 'shipped_at' => now()->subDays(20)]);
        $this->remote(104, ['batch-status' => 'SENT', 'last-oper-type' => 'PROCESSING', 'human-operation-name' => 'Сортировка']);

        $this->service()->syncShipment($shipment);

        $this->assertSame('returning', $shipment->refresh()->post_status);
    }

    public function test_parcel_without_movement_two_days_after_acceptance_is_not_accepted(): void
    {
        $fresh = $this->created($this->order(), 105);
        $fresh->update(['state' => 'shipped', 'shipped_at' => now()->subDay()]);
        $stuck = $this->created($this->order(), 106);
        $stuck->update(['state' => 'shipped', 'shipped_at' => now()->subDays(3)]);
        $this->remote(105, ['batch-status' => 'ACCEPTED']);
        $this->remote(106, ['batch-status' => 'ACCEPTED']);

        $this->service()->syncShipment($fresh);
        $this->service()->syncShipment($stuck);

        $this->assertSame(['in_transit', 'not_accepted'], [$fresh->refresh()->post_status, $stuck->refresh()->post_status]);
    }

    public function test_shipment_returned_to_new_or_deleted_in_the_cabinet(): void
    {
        $back = $this->created($this->order(), 107);
        $back->update(['state' => 'in_batch', 'batch_name' => '77']);
        $gone = $this->created($this->order(), 108);
        $unknown = $this->created($this->order(), 109);
        Http::fake([
            '*/1.0/shipment/*' => Http::response([], 404),
            '*/1.0/backlog/107' => Http::response(['id' => 107, 'barcode' => '80200000000107']),
            '*/1.0/backlog/108' => Http::response(['code' => '1001', 'sub-code' => 'RESOURCE_NOT_FOUND'], 404),
            '*/1.0/backlog/109' => Http::response('', 500),
        ]);

        foreach ([$back, $gone, $unknown] as $shipment) {
            $this->service()->syncShipment($shipment);
        }

        $this->assertSame(['created', 'new', null], [$back->refresh()->state, $back->post_status, $back->batch_name]);
        $this->assertSame('deleted', $gone->refresh()->state);
        $this->assertSame('created', $unknown->refresh()->state, 'Сбой Почты — не повод считать отправление удалённым.');
    }

    public function test_schedule_skips_finished_and_recently_checked_shipments(): void
    {
        $done = $this->created($this->order(), 110);
        $done->update(['state' => 'shipped', 'post_status' => 'delivered', 'tracking_finished_at' => now()]);
        $recent = $this->created($this->order(), 111);
        $recent->update(['state' => 'shipped', 'tracked_at' => now()->subHour()]);
        $due = $this->created($this->order(), 112);
        $this->remote(112, []);

        $this->assertSame(['checked' => 1, 'changed' => 1], $this->service()->syncShipments());
        $this->assertSame('to_handover', $due->refresh()->post_status);
    }

    public function test_order_sent_by_hand_in_the_cabinet_is_found_by_its_number(): void
    {
        $order = $this->order('russian_post_courier', ['status' => 'shipped']);
        $twice = $this->order();
        $row = fn (int $id, Order $order) => ['id' => $id, 'order-num' => (string) $order->order_number, 'barcode' => '80200000000'.$id, 'batch-name' => '5'.$id, 'batch-status' => 'SENT',
            'mail-type' => 'POSTAL_PARCEL', 'mail-category' => 'WITH_DECLARED_VALUE', 'mass' => 500, 'last-oper-type' => 'PROCESSING', 'human-operation-name' => 'Сортировка'];
        Http::fake(fn (Request $request) => match (true) {
            str_contains($request->url(), '/shipment/search') && str_contains(urldecode($request->url()), (string) $order->order_number) => Http::response([$row(201, $order)]),
            str_contains($request->url(), '/shipment/search') && str_contains(urldecode($request->url()), (string) $twice->order_number) => Http::response([$row(202, $twice), $row(203, $twice)]),
            str_ends_with($request->url(), '/1.0/shipment/201') => Http::response($row(201, $order)),
            default => Http::response([]),
        });

        $this->service()->adoptFromCabinet();

        $shipment = PochtaShipment::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(['shipped', 'in_transit', '80200000000201'], [$shipment->state, $shipment->post_status, $shipment->barcode]);
        $this->assertSame('80200000000201', $order->fresh()->legacy_meta['russian_post_tracking_number']);
        $this->assertFalse(PochtaShipment::where('order_id', $twice->id)->exists(), 'Два отправления с одним номером: не угадываем.');
    }

    public function test_statuses_tab_counts_sections_and_the_order_card_shows_the_track(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $order = $this->order();
        $shipment = $this->created($order, 120);
        $shipment->update(['state' => 'in_batch', 'barcode' => '80200000000120', 'batch_name' => '5120']);

        $data = $this->getJson('/api/pochta/shipments?tab=statuses&status=to_handover')->assertOk()->json();
        $this->assertSame(['Новые', 'На декларировании', 'К сдаче', 'Не принятые', 'В пути', 'Возвраты', 'Вручены'], array_column($data['statuses'], 'label'));
        $this->assertSame('К сдаче', collect($data['rows'])->firstWhere('order_id', $order->id)['post_status_label']);
        $this->assertNull(collect($this->getJson('/api/pochta/shipments?tab=statuses&status=returning')->json('rows'))->firstWhere('order_id', $order->id));

        $this->getJson("/api/orders/{$order->id}/view")->assertOk()
            ->assertJsonPath('pochta_shipment.barcode', '80200000000120')->assertJsonPath('pochta_shipment.post_status_label', 'К сдаче');
        $this->getJson("/api/orders/{$this->order()->id}/view")->assertOk()->assertJsonPath('pochta_shipment', null);
    }

    public function test_checkout_price_and_term_follow_the_settings_while_the_module_shows_the_raw_tariff(): void
    {
        Sanctum::actingAs(User::factory()->create());
        // 648,86 ₽ и 11–12 дней; 100 ₽ + 5 % должны дать ровно 105 ₽, а не 106.
        Http::fake(['*/1.0/tariff' => Http::sequence()->push(['total-rate' => 53185, 'total-vat' => 11701, 'delivery-time' => ['min-days' => 11, 'max-days' => 12]])->push(['total-rate' => 10000, 'total-vat' => 0, 'delivery-time' => ['max-days' => 3]])]);
        $quote = fn (int $mass) => (new PochtaDeliveryService())->calculateTariffs('russian_post_office', ['index' => '630099'], [['weight' => $mass / 1000, 'quantity' => 1, 'price' => 1500]])[0];

        $plain = $quote(400);
        $this->assertSame([649.0, ['min' => 11, 'max' => 12]], [$plain['price'], $plain['period']]);
        $this->assertArrayNotHasKey('kopecks', $plain);

        $this->postJson('/api/pochta/settings', ['extra_days' => 2, 'vat_percent' => 5])->assertOk()->assertJsonPath('settings.extra_days', 2);
        $this->assertSame([682.0, ['min' => 13, 'max' => 14]], [$quote(400)['price'], $quote(400)['period']], '648,86 × 1,05 = 681,30 → 682');
        $this->assertSame([105.0, ['min' => 5, 'max' => 5]], [$quote(900)['price'], $quote(900)['period']]);

        $order = $this->order('russian_post_office');
        $this->app->forgetInstance(PochtaDeliveryService::class);
        $this->assertSame([2, 5], array_values($this->getJson('/api/pochta/settings')->json('settings')));
        $this->postJson('/api/pochta/settings', ['extra_days' => 99, 'vat_percent' => 5])->assertStatus(422);
    }

    // ------------------------------------------------------------------ постамат с сайта и статус «Доставлен» (2 января 2027)

    private function postamatOrder(array $extra = [], string $code = 'russian_post_postamat'): Order
    {
        return $this->order($code, $extra + ['delivery_data' => ['provider' => 'pochta', 'delivery_type' => 'postamat', 'tariff_code' => 'ONLINE_PARCEL',
            'destination' => ['index' => '990600', 'city' => 'Москва', 'country_code' => 'RU'],
            'pvz' => ['code' => '990600', 'address' => 'Люберцы, Октябрьский пр-кт, 1', 'city' => 'Люберцы', 'region' => 'Московская обл']]], ['postal_code' => '990600', 'city' => 'Москва', 'region' => 'Москва']);
    }

    public function test_postamat_chosen_on_the_site_is_ready_to_send(): void
    {
        $this->creatable();
        $order = $this->postamatOrder();

        $draft = $this->service()->draft($order);

        $this->assertSame(['POSTAMAT', 'postamat', '990600', 'Люберцы', 'Московская обл'], [$draft['mail_type'], $draft['to'], $draft['address']['index'], $draft['address']['city'], $draft['address']['region']]);
        $this->assertSame('Октябрьский пр-кт, 1', $draft['address']['line']);
        $this->service()->create($order, ['mail_type' => $draft['mail_type'], 'mass' => $draft['mass'], 'declared_value' => $draft['declared_value'], 'recipient' => $draft['recipient'], 'address' => $draft['address']]);
        $payload = $this->sentBodies('PUT', '/2.0/user/backlog')[0][0];
        $this->assertSame(['COMBINED_WITH_DECLARED_VALUE', ['delivery-point-index' => '990600'], 'Люберцы', 'DEMAND'], [$payload['mail-category'], $payload['ecom-data'], $payload['place-to'], $payload['address-type-to']]);
        $this->assertNotEmpty($payload['dimension-type']);
    }

    public function test_locker_index_is_not_reused_after_the_method_is_changed(): void
    {
        Http::fake($this->point());

        $this->assertSame('', $this->service()->draft($this->postamatOrder([], 'russian_post_courier'))['address']['index']);
        $this->assertSame('', $this->service()->draft($this->order('russian_post_postamat'))['address']['index'], 'Индекс дома не выдаём за постамат.');
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string}> */
    public static function deliveredCases(): array
    {
        $given = ['last-oper-type' => 'GIVING', 'last-oper-attr' => 'GIVING_RECIPIENT', 'human-operation-name' => 'Получено адресатом'];

        return [
            'отгружен' => ['shipped', $given, 'delivered'],
            'иностранная почта' => ['shipped', ['last-oper-type' => 'ACCEPTING', 'human-operation-name' => 'Получено'], 'delivered'],
            'нашли уже вручённой' => ['processing', $given, 'delivered'],
            'отменён' => ['cancelled', $given, 'cancelled'],
            'возврат оплаты' => ['return_payment', $given, 'return_payment'],
            'вернулось отправителю' => ['shipped', ['last-oper-type' => 'GIVING', 'last-oper-attr' => 'GIVING_SENDER', 'human-operation-name' => 'Получено отправителем'], 'shipped'],
            'в пути' => ['shipped', ['last-oper-type' => 'PROCESSING', 'human-operation-name' => 'Сортировка'], 'shipped'],
            'лежит в постамате' => ['shipped', ['last-oper-type' => 'PROCESSING', 'human-operation-name' => 'Получено в почтомате'], 'shipped'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('deliveredCases')]
    public function test_order_is_delivered_only_when_the_recipient_has_the_parcel(string $was, array $info, string $becomes): void
    {
        $order = $this->order('russian_post_office', ['status' => $was]);
        $shipment = $this->created($order, 301);
        $this->remote(301, $info + ['batch-status' => 'SENT']);

        $this->service()->syncShipment($shipment);

        $this->assertSame($becomes, $order->fresh()->status->value);
        if ($becomes === 'delivered') {
            $this->assertNotNull($shipment->fresh()->tracking_finished_at, 'Статус сохранился без ошибки.');
        }
    }

    public function test_parcel_waiting_in_the_locker_is_followed_until_it_is_taken(): void
    {
        $order = $this->postamatOrder(['status' => 'shipped']);
        $shipment = $this->created($order, 302);
        $row = ['id' => 302, 'barcode' => '80200000000302', 'batch-name' => '5302', 'batch-status' => 'SENT', 'mail-type' => 'ONLINE_PARCEL'];
        Http::fake(['*/1.0/shipment/302' => Http::sequence()
            ->push($row + ['last-oper-type' => 'PROCESSING', 'human-operation-name' => 'Получено в почтомате'])
            ->push($row + ['last-oper-type' => 'GIVING', 'last-oper-attr' => 'GIVING_RECIPIENT', 'human-operation-name' => 'Вручение адресату через почтомат'])]);

        $this->service()->syncShipment($shipment);
        $this->assertSame(['in_transit', null, 'shipped'], [$shipment->refresh()->post_status, $shipment->tracking_finished_at, $order->fresh()->status->value]);

        $this->service()->syncShipment($shipment);
        $this->assertSame(['delivered', 'delivered'], [$shipment->refresh()->post_status, $order->fresh()->status->value]);
        $this->assertNotNull($shipment->tracking_finished_at);
    }

    public function test_cdek_locker_left_in_the_order_is_not_taken_for_a_pochta_one(): void
    {
        Http::fake($this->point());
        $cdek = ['delivery_data' => ['provider' => 'cdek', 'delivery_type' => 'postamat', 'tariff_code' => 368, 'pvz' => ['code' => 'MSK123456', 'address' => 'Тверская, 1']]];

        $draft = $this->service()->draft($this->order('russian_post_postamat', $cdek));

        $this->assertSame(['POSTAMAT', ''], [$draft['mail_type'], $draft['address']['index']]);
        $this->assertSame('630099', $this->service()->draft($this->order('russian_post_courier', $cdek))['address']['index'], 'Курьеру остаётся индекс адреса.');
    }

    public function test_documents_endpoint_returns_the_pdf(): void
    {
        Sanctum::actingAs(User::factory()->create());
        Http::fake(['*/1.0/forms/9001/f103pdf' => Http::response('%PDF-1.4 f103', 200, ['Content-Type' => 'application/pdf'])]);
        PochtaBatch::create(['name' => '9001', 'status' => 'CREATED']);

        $this->get('/api/pochta/batches/9001/f103')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }
}
