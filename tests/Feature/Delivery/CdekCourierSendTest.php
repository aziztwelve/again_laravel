<?php

namespace Tests\Feature\Delivery;

use App\Jobs\CreateCdekOrderJob;
use App\Jobs\PushOrderTracksToMoySkladJob;
use App\Jobs\SyncOrderToMoySkladJob;
use App\Models\CdekOrder;
use App\Models\DeliveryMethod;
use App\Models\Order;
use App\Models\OrderAddress;
use App\Models\User;
use App\Services\Delivery\CdekDeliveryService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

/**
 * Курьер СДЭК без тарифа (заказ 42461, Алматы): тариф считается по адресу при нажатии «Отправить в СДЭК»,
 * без повторного сохранения адреса; если посчитать нельзя, менеджер видит, что именно поправить.
 */
class CdekCourierSendTest extends TestCase
{
    use DatabaseTransactions;

    private const ALMATY = [['code' => 4756, 'full_name' => 'Алматы, городской округ Алматы, Казахстан']];

    private const ASTANA = [['code' => 4961, 'full_name' => 'Астана, Казахстан']];

    private const TARIFF = ['tariff_code' => 139, 'tariff_name' => 'Посылка дверь-дверь', 'price' => 795.0, 'delivery_mode' => 1, 'period' => ['min' => 5, 'max' => 7]];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Bus::fake();
        \App\Models\Country::firstOrCreate(['code' => 'KZ'], ['name' => 'Казахстан']);
        Sanctum::actingAs(User::factory()->create());
    }

    private function method(string $code = 'cdek_courier'): DeliveryMethod
    {
        return DeliveryMethod::firstOrCreate(['code' => $code], ['name' => $code, 'is_active' => true]);
    }

    /** Заказ как 42461: оплачен, курьер СДЭК, доставка 500 ₽, данных доставки нет. */
    private function order(array $address = [], array $attributes = []): Order
    {
        $order = Order::create([
            'order_number' => 'CS-'.uniqid(),
            'status' => 'new',
            'payment_status' => 'paid',
            'total_amount' => 8400,
            'delivery_cost' => 500,
            'delivery_method_id' => $this->method()->id,
            'delivery_data' => null,
            ...$attributes,
        ]);
        OrderAddress::create([
            'order_id' => $order->id,
            'country' => 'Казахстан',
            'city' => 'Алматы (Алма-Ата)',
            'address' => 'ул. Красногорская, д. 35/1а',
            'recipient_first_name' => 'Тест',
            'recipient_last_name' => 'Покупатель',
            'recipient_phone' => '+79990000000',
            ...$address,
        ]);

        return $order;
    }

    /**
     * Сервис СДЭК без обращений к API: справочник городов и расчёт тарифа подменены.
     *
     * @param  array<string, array>  $cities  город => ответ справочника
     */
    private function cdek(array $cities = ['Алматы' => self::ALMATY], array $tariffs = [self::TARIFF]): CdekDeliveryService
    {
        $service = Mockery::mock(CdekDeliveryService::class, [['sender' => ['city_code' => 44, 'address' => 'Москва, ул. Тестовая, 1']]])->makePartial();
        $service->shouldReceive('cities')->andReturnUsing(fn (string $name) => $cities[$name] ?? []);
        $service->shouldReceive('calculateTariffs')->andReturn($tariffs)->byDefault();
        $this->app->instance(CdekDeliveryService::class, $service);

        return $service;
    }

    private function send(Order $order)
    {
        return $this->postJson("/api/orders/{$order->id}/cdek-delivery/create");
    }

    public function test_send_counts_the_courier_tariff_from_the_address_and_queues_the_request(): void
    {
        $this->cdek();
        $order = $this->order();

        $this->send($order)->assertOk()
            ->assertJsonPath('message', 'Заявка СДЭК поставлена в очередь на создание.');

        $order->refresh();
        $this->assertSame(4756, $order->delivery_data['destination']['city_code']);
        $this->assertSame('ул. Красногорская, д. 35/1а', $order->delivery_data['destination']['address']);
        $this->assertSame(139, $order->delivery_data['tariff_code']);
        // Стоимость доставки и сумма заказа не меняются: тариф СДЭК — это наш расход, а не цена для клиента.
        $this->assertSame('500.00', (string) $order->delivery_cost);
        $this->assertSame('8400.00', (string) $order->total_amount);

        $cdekOrder = CdekOrder::where('order_id', $order->id)->firstOrFail();
        $this->assertSame('QUEUED', $cdekOrder->creation_state);
        $this->assertSame(139, (int) $cdekOrder->tariff_code);
        $this->assertSame('795.00', (string) $cdekOrder->price);
        $this->assertNull($cdekOrder->last_error);

        Bus::assertDispatched(CreateCdekOrderJob::class);
        // В МойСклад ничего не уходит: там заказ живёт своей жизнью (42461 «Отменён»).
        Bus::assertNotDispatched(SyncOrderToMoySkladJob::class);
        Bus::assertNotDispatched(PushOrderTracksToMoySkladJob::class);
    }

    public function test_repeated_send_after_the_old_tariff_error_clears_it(): void
    {
        // 42461: заявка осталась с текстом «не выбран тариф» от 3 декабря и пустым тарифом.
        $this->cdek();
        $order = $this->order();
        CdekOrder::create([
            'order_id' => $order->id, 'external_order_number' => CdekOrder::externalNumberFor($order),
            'delivery_type' => 'courier', 'tariff_code' => 0, 'creation_state' => 'NEW',
            'last_error' => 'В заказе нет данных доставки СДЭК: не выбран тариф.',
        ]);

        $this->send($order)->assertOk();

        $cdekOrder = CdekOrder::where('order_id', $order->id)->firstOrFail();
        $this->assertSame('QUEUED', $cdekOrder->creation_state);
        $this->assertSame(139, (int) $cdekOrder->tariff_code);
        $this->assertNull($cdekOrder->last_error);
    }

    public function test_unknown_city_tells_the_manager_to_pick_it_from_the_hint(): void
    {
        $service = $this->cdek();
        $service->shouldNotReceive('calculateTariffs');
        $order = $this->order(['city' => 'Нигдеград']);

        $this->send($order)->assertStatus(422)->assertJsonPath(
            'message',
            'СДЭК не нашёл город «Нигдеград» (страна: Казахстан). Откройте заказ, «Доставка» → «Изменить», выберите город из подсказки при вводе и сохраните.',
        );

        $this->assertNull($order->fresh()->delivery_data);
        $this->assertStringContainsString('Нигдеград', (string) CdekOrder::where('order_id', $order->id)->value('last_error'));
        Bus::assertNotDispatched(CreateCdekOrderJob::class);
    }

    public function test_missing_street_is_named_and_cdek_is_not_asked(): void
    {
        $service = $this->cdek();
        $service->shouldNotReceive('cities');
        $service->shouldNotReceive('calculateTariffs');
        $order = $this->order(['address' => '']);

        $this->send($order)->assertStatus(422)->assertJsonPath(
            'message',
            'Тариф СДЭК не посчитан: в адресе доставки не указаны улица и дом. Откройте заказ, «Доставка» → «Изменить», исправьте адрес и сохраните.',
        );
        Bus::assertNotDispatched(CreateCdekOrderJob::class);
    }

    public function test_missing_city_is_named(): void
    {
        $service = $this->cdek();
        $service->shouldNotReceive('cities');
        $order = $this->order(['city' => null]);

        $this->send($order)->assertStatus(422)
            ->assertJsonPath('message', 'Тариф СДЭК не посчитан: в адресе доставки не указан город. Откройте заказ, «Доставка» → «Изменить», исправьте адрес и сохраните.');
    }

    public function test_city_found_but_no_tariff_is_reported_as_such(): void
    {
        $this->cdek(tariffs: []);
        $order = $this->order();

        $this->send($order)->assertStatus(422)->assertJsonPath(
            'message',
            'СДЭК не вернул тариф для адреса в городе «Алматы (Алма-Ата)». Проверьте адрес и повторите; если ошибка останется, проверьте тарифы в настройках СДЭК.',
        );
        $this->assertNull($order->fresh()->delivery_data);
        Bus::assertNotDispatched(CreateCdekOrderJob::class);
    }

    public function test_courier_order_with_a_tariff_is_sent_as_is(): void
    {
        $service = $this->cdek();
        $service->shouldNotReceive('calculateTariffs');
        $data = ['provider' => 'cdek', 'delivery_type' => 'courier', 'tariff_code' => 137, 'price' => 600.0, 'destination' => ['city_code' => 4756, 'address' => 'Абая 1']];
        $order = $this->order(attributes: ['delivery_data' => $data]);

        $this->send($order)->assertOk();

        $this->assertSame(137, $order->fresh()->delivery_data['tariff_code']);
        Bus::assertDispatched(CreateCdekOrderJob::class);
    }

    public function test_saving_a_city_cdek_cannot_find_returns_a_warning(): void
    {
        $this->cdek(['Астана' => self::ASTANA]);
        $old = ['provider' => 'cdek', 'delivery_type' => 'courier', 'tariff_code' => 482, 'price' => 900.0, 'destination' => ['city_code' => 4961, 'address' => 'Сарайшык 34']];
        $order = $this->order(['city' => 'Астана', 'address' => 'Сарайшык 34'], ['delivery_data' => $old]);

        $this->putJson("/api/orders/{$order->id}", [
            'delivery_address' => ['country' => 'Казахстан', 'city' => 'Нигдеград', 'address' => 'Улица 1'],
        ])->assertOk()->assertJsonPath(
            'warning',
            'СДЭК не нашёл город «Нигдеград»: в данных доставки остался прежний город. Выберите город из подсказки при вводе и сохраните ещё раз.',
        );

        // Данные СДЭК остались от Астаны: заявка ушла бы не в тот город, поэтому и предупреждаем.
        $this->assertSame(4961, $order->fresh()->delivery_data['destination']['city_code']);
    }

    public function test_saving_a_city_cdek_finds_returns_no_warning(): void
    {
        $this->cdek();
        $order = $this->order(['city' => 'Астана']);

        $this->putJson("/api/orders/{$order->id}", [
            'delivery_address' => ['country' => 'Казахстан', 'city' => 'Алматы (Алма-Ата)', 'address' => 'ул. Красногорская, д. 35/1а'],
        ])->assertOk()->assertJsonPath('warning', null);

        $this->assertSame(4756, $order->fresh()->delivery_data['destination']['city_code']);
        $this->assertSame(139, $order->fresh()->delivery_data['tariff_code']);
    }

    public function test_saving_without_address_change_returns_no_warning(): void
    {
        $this->cdek();
        $order = $this->order();

        $this->putJson("/api/orders/{$order->id}", ['seller_comment' => 'Позвонить клиенту'])
            ->assertOk()->assertJsonPath('warning', null);
    }

    public function test_new_courier_order_without_a_tariff_gets_the_reason_right_away(): void
    {
        $this->cdek();
        $order = $this->order(['city' => 'Нигдеград'], ['payment_status' => 'pending']);

        $this->assertStringStartsWith(
            'СДЭК не нашёл город «Нигдеград»',
            (string) app(CdekDeliveryService::class)->courierWarning($order),
        );
    }

    public function test_no_warning_once_the_cdek_request_exists_or_for_other_methods(): void
    {
        $service = $this->cdek();
        $service->shouldNotReceive('cities');

        $sent = $this->order();
        CdekOrder::create([
            'order_id' => $sent->id, 'external_order_number' => CdekOrder::externalNumberFor($sent),
            'delivery_type' => 'courier', 'tariff_code' => 139, 'creation_state' => 'SUCCESSFUL', 'cdek_uuid' => 'uuid-1',
        ]);
        $pickup = $this->order(attributes: ['delivery_method_id' => $this->method('cdek_pickup')->id]);
        $shipped = $this->order(attributes: ['status' => 'shipped']);

        $this->assertNull($service->courierWarning($sent));
        $this->assertNull($service->courierWarning($pickup));
        $this->assertNull($service->courierWarning($shipped));
    }
}
