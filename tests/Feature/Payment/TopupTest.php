<?php

namespace Tests\Feature\Payment;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Events\OrderPaid;
use App\Models\Client;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Notifications\Jobs\SendNotificationJob;
use App\Services\Order\OrderPaymentBalance;
use App\Services\Order\OrderUpdateService;
use App\Services\Payment\RobokassaService;
use App\Services\Payment\YandexPayService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Доплата по оплаченному заказу (docs/tasks/order-edit-scenarios.md, п. 3.4): менеджер отправляет ссылку,
 * клиент платит остаток тем же способом. Нужна БД — запускать на серверной копии.
 */
class TopupTest extends TestCase
{
    use DatabaseTransactions;

    private const SECRET = 'test-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'payment.providers.cloudpayment.enabled' => true,
            'payment.providers.cloudpayment.public_id' => 'pk_test_terminal',
            'payment.providers.cloudpayment.api_secret' => self::SECRET,
            'payment.providers.robokassa.enabled' => true,
            'payment.providers.robokassa.allowed_emails' => [],
            'payment.providers.robokassa.merchant_login' => 'again8',
            'payment.providers.robokassa.password1' => 'pass-one',
            'payment.providers.robokassa.password2' => 'pass-two',
            'payment.providers.robokassa.is_test' => false,
            'payment.providers.robokassa.hash_algo' => 'md5',
            'payment.providers.robokassa.send_receipt' => true,
            'payment.providers.yandexpay.enabled' => true,
            'payment.providers.yandexpay.env' => 'sandbox',
            'payment.providers.yandexpay.merchant_id' => 'merchant-test',
            'payment.providers.yandexpay.api_key' => 'merchant-test',
            'payment.providers.yandexpay.api_url' => 'https://yandex-pay.test',
            'app.frontend_url' => 'https://shop.example',
        ]);
        app()->forgetInstance('payment');
        Bus::fake([SendNotificationJob::class]);
        Event::fake([OrderPaid::class]);
        Sanctum::actingAs(User::factory()->create());
    }

    /** Оплаченный заказ на $paid, итог которого вырос до $total (к доплате $total − $paid). */
    private function orderWithDebt(string $method = 'card_ru', float $paid = 3000, float $total = 5000): Order
    {
        $client = Client::create(['email' => 'topup-'.uniqid().'@example.com']);
        $order = Order::factory()->create([
            'client_id' => $client->id,
            'payment_method' => $method,
            'payment_status' => PaymentStatus::PAID,
            'status' => OrderStatus::PROCESSING,
            'total_amount' => $total,
            'delivery_cost' => 0,
            'view_token' => bin2hex(random_bytes(16)),
        ]);
        Payment::create([
            'order_id' => $order->id, 'provider' => $method === 'robokassa' ? 'robokassa' : 'cloudpayment', 'amount' => $paid,
            'currency' => 'RUB', 'status' => Payment::STATUS_COMPLETED, 'provider_payment_id' => '9001',
        ]);

        return $order;
    }

    private function request(Order $order, array $body = [])
    {
        return $this->postJson("/api/orders/{$order->id}/topup", $body);
    }

    private function intent(Order $order, string $provider = 'cloudpayments')
    {
        return $this->postJson("/api/public/orders/{$order->view_token}/{$provider}/intent");
    }

    private function webhook(string $path, array $payload)
    {
        $body = json_encode($payload);

        return $this->call('POST', "/api/webhooks/cloudpayments/{$path}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_CONTENT_HMAC' => base64_encode(hash_hmac('sha256', $body, self::SECRET, true)),
        ], $body);
    }

    // === Запрос ссылки менеджером ===

    public function test_manager_sends_the_link_and_the_client_is_notified(): void
    {
        $order = $this->orderWithDebt();

        $this->request($order, ['reason' => 'Добавили товар по вашей просьбе'])
            ->assertOk()
            ->assertJsonPath('topup.requested', true)
            ->assertJsonPath('topup.open', true)
            ->assertJsonPath('topup.amount_due', 2000);

        $this->assertNotNull($order->fresh()->topup_requested_at);
        $this->assertTrue($order->history()->where('description', 'like', 'Клиенту отправлена ссылка на доплату 2 000,00 ₽%')->exists());
        Bus::assertDispatchedTimes(SendNotificationJob::class, 1);
        Bus::assertDispatched(SendNotificationJob::class, function (SendNotificationJob $job) use ($order) {
            $props = (array) $job;
            $message = collect($props)->first(fn ($v, $k) => str_ends_with((string) $k, 'message'));
            $data = collect($props)->first(fn ($v, $k) => str_ends_with((string) $k, 'data'));

            return str_contains($message, 'нужна доплата 2 000 ₽')
                && str_contains($message, 'Добавили товар по вашей просьбе')
                && str_contains($message, '/orders/'.$order->view_token)
                && $data['type'] === 'order_topup';
        });
    }

    public function test_double_click_in_the_same_minute_sends_one_message(): void
    {
        $order = $this->orderWithDebt();
        $this->request($order)->assertOk();
        $this->request($order)->assertOk();

        Bus::assertDispatchedTimes(SendNotificationJob::class, 1);
    }

    public function test_link_is_refused_for_unpaid_settled_cancelled_and_unsupported_orders(): void
    {
        $unpaid = $this->orderWithDebt();
        $unpaid->update(['payment_status' => PaymentStatus::PENDING]);
        $this->request($unpaid)->assertStatus(422)->assertJsonPath('message', 'Заказ не оплачен: клиент оплачивает его обычной ссылкой на заказ.');

        $settled = $this->orderWithDebt('card_ru', 3000, 3000);
        $this->request($settled)->assertStatus(422)->assertJsonPath('message', 'По заказу нет остатка к доплате.');

        $cancelled = $this->orderWithDebt();
        $cancelled->update(['status' => OrderStatus::CANCELLED]);
        $this->request($cancelled)->assertStatus(422);

        $cash = $this->orderWithDebt('cash_on_delivery');
        $this->request($cash)->assertStatus(422);
        $this->assertStringContainsString('не поддерживает онлайн-доплату', $this->request($cash)->json('message'));

        Bus::assertNothingDispatched();
    }

    public function test_cancelling_the_link_closes_the_top_up(): void
    {
        $order = $this->orderWithDebt();
        $this->request($order)->assertOk();
        $this->assertTrue($order->fresh()->isTopupOpen());

        $this->deleteJson("/api/orders/{$order->id}/topup")->assertOk()->assertJsonPath('topup.requested', false);

        $this->assertFalse($order->fresh()->isTopupOpen());
        $this->intent($order->fresh())->assertStatus(422);
    }

    public function test_an_edit_that_settles_the_debt_clears_the_request(): void
    {
        $order = $this->orderWithDebt();
        $this->request($order)->assertOk();

        // Менеджер вернул сумму заказа к оплаченной.
        $order->update(['total_amount' => 3000]);
        app(OrderUpdateService::class)->update($order->fresh(), ['notes' => 'правка']);

        $this->assertNull($order->fresh()->topup_requested_at);
    }

    // === CloudPayments ===

    public function test_paid_order_without_a_request_cannot_be_paid_again(): void
    {
        $order = $this->orderWithDebt();

        $this->intent($order)->assertStatus(422);
        $this->assertSame(1, Payment::query()->where('order_id', $order->id)->count());
    }

    public function test_cloudpayments_intent_charges_only_the_remainder_with_a_single_line_receipt(): void
    {
        $order = $this->orderWithDebt();
        $this->request($order)->assertOk();

        $response = $this->intent($order)->assertOk()->assertJsonPath('success', true);

        $payment = $response->json('payment');
        $this->assertSame(2000.0, (float) $payment['amount']);
        $this->assertSame(1, count($payment['receipt']['items']));
        $this->assertSame('Доплата по заказу №'.$order->order_number, $payment['receipt']['items'][0]['label']);
        $this->assertSame(2000.0, (float) $payment['receipt']['items'][0]['amount']);
        $this->assertEquals(['electronic' => 2000], $payment['receipt']['amounts']);
        $this->assertStringContainsString('Доплата', $payment['description']);

        $row = Payment::query()->where('order_id', $order->id)->latest('id')->first();
        $this->assertSame('topup', $row->kind);
        $this->assertSame(Payment::STATUS_PENDING, $row->status);
    }

    public function test_topup_payment_completes_the_debt_and_keeps_the_order_paid(): void
    {
        $order = $this->orderWithDebt();
        $this->request($order)->assertOk();
        $paymentId = $this->intent($order)->json('payment.metadata.payment_id');
        $body = ['Amount' => 2000, 'Currency' => 'RUB', 'TransactionId' => 7100, 'Data' => json_encode(['Metadata' => ['payment_id' => $paymentId]])];

        $this->webhook('check', $body)->assertOk()->assertJsonPath('code', 0);
        $this->webhook('pay', $body)->assertOk()->assertJsonPath('code', 0);
        $this->webhook('pay', $body)->assertOk();

        $order->refresh();
        $this->assertSame(PaymentStatus::PAID, $order->payment_status);
        $this->assertNull($order->topup_requested_at, 'остаток закрыт, ссылка больше не нужна');
        $balance = app(OrderPaymentBalance::class)->forOrder($order);
        $this->assertSame('settled', $balance['state']);
        $this->assertSame(5000.0, $balance['paid']);
        $this->assertSame(1, $order->history()->where('description', 'like', 'Доплата 2 000,00 ₽ получена%')->count());
        Event::assertNotDispatched(OrderPaid::class);
    }

    public function test_second_topup_payment_is_rejected_when_the_first_already_covered_the_debt(): void
    {
        $order = $this->orderWithDebt();
        $this->request($order)->assertOk();
        $first = $this->intent($order)->json('payment.metadata.payment_id');
        $second = $this->intent($order)->json('payment.metadata.payment_id');
        $this->webhook('pay', ['Amount' => 2000, 'Currency' => 'RUB', 'TransactionId' => 7101, 'Data' => json_encode(['Metadata' => ['payment_id' => $first]])])->assertOk();

        $this->webhook('check', ['Amount' => 2000, 'Currency' => 'RUB', 'TransactionId' => 7102, 'Data' => json_encode(['Metadata' => ['payment_id' => $second]])])
            ->assertOk()->assertJsonPath('code', 12);
    }

    public function test_public_order_page_data_offers_the_top_up_only_after_the_link_was_sent(): void
    {
        $order = $this->orderWithDebt();

        $this->getJson("/api/public/orders/{$order->view_token}")
            ->assertOk()->assertJsonPath('order.topup.available', false)->assertJsonPath('order.topup.amount', 0);

        $this->request($order)->assertOk();

        $this->getJson("/api/public/orders/{$order->view_token}")
            ->assertOk()->assertJsonPath('order.topup.available', true)->assertJsonPath('order.topup.amount', 2000);
    }

    public function test_old_orders_with_a_mismatch_do_not_get_a_pay_button(): void
    {
        // 275 заказов на боевой базе оплачены не на всю сумму; без ссылки менеджера доплаты у них нет.
        $order = $this->orderWithDebt();

        $this->getJson("/api/public/orders/{$order->view_token}")->assertJsonPath('order.topup.available', false);
        $this->assertFalse($order->isTopupOpen());
    }

    // === Robokassa ===

    public function test_robokassa_intent_charges_the_remainder_with_a_single_line_receipt(): void
    {
        Http::fake(['*' => Http::response('<Result><Code>3</Code></Result>')]);
        $order = $this->orderWithDebt('robokassa');
        $order->update(['order_number' => '42500']);
        // Первая оплата уже заняла номер счёта = номер заказа (так её создаёт intent).
        Payment::query()->where('order_id', $order->id)->update(['provider_payment_id' => '42500']);
        $this->request($order)->assertOk();

        $response = $this->intent($order, 'robokassa')->assertOk();

        $fields = $response->json('fields');
        $this->assertSame('2000.00', $fields['OutSum']);
        $receipt = json_decode(urldecode($fields['Receipt']), true);
        $this->assertCount(1, $receipt['items']);
        $this->assertSame(2000.0, (float) $receipt['items'][0]['sum']);
        $this->assertStringContainsString('Доплата по заказу', $receipt['items'][0]['name']);
        $this->assertArrayNotHasKey('ExpirationDate', $fields);
        $payment = Payment::query()->where('order_id', $order->id)->latest('id')->first();
        $this->assertSame('topup', $payment->kind);
        $this->assertNotSame('42500', $payment->provider_payment_id, 'номер счёта доплаты не совпадает с номером первой оплаты');

        $inv = (int) $payment->provider_payment_id;
        $data = ['OutSum' => '2000.000000', 'InvId' => (string) $inv];
        app(RobokassaService::class)->confirmPayment($data);

        $this->assertSame(Payment::STATUS_COMPLETED, $payment->fresh()->status);
        $this->assertNull($order->fresh()->topup_requested_at);
        $this->assertSame(PaymentStatus::PAID, $order->fresh()->payment_status);
        $this->assertSame(1, $order->history()->where('description', 'like', 'Доплата 2 000,00 ₽ получена%')->count());
    }

    // === Яндекс Пэй ===

    public function test_yandex_pay_intent_sends_a_single_topup_line_and_completion_keeps_the_order_paid(): void
    {
        $order = $this->orderWithDebt('yandex_pay');
        $this->request($order)->assertOk();
        Http::fake(['https://yandex-pay.test/api/merchant/v1/orders' => Http::response(['data' => ['paymentUrl' => 'https://sandbox.pay.yandex.ru/pay/topup']])]);

        $result = app(YandexPayService::class)->intent($order->fresh());

        $this->assertSame('https://sandbox.pay.yandex.ru/pay/topup', $result['payment_url']);
        Http::assertSent(function (Request $request): bool {
            $body = $request->data();

            return $body['cart']['total']['amount'] === '2000.00'
                && count($body['cart']['items']) === 1
                && str_contains($body['cart']['items'][0]['title'] ?? '', 'Доплата по заказу');
        });
        $payment = Payment::query()->where('order_id', $order->id)->where('provider', 'yandexpay')->firstOrFail();
        $this->assertSame('topup', $payment->kind);

        Http::fake(['https://yandex-pay.test/api/merchant/v1/orders/*' => Http::response(['data' => ['order' => [
            'merchantId' => 'merchant-test',
            'orderId' => $payment->provider_payment_id,
            'orderAmount' => '2000.00',
            'paymentStatus' => 'CAPTURED',
        ]]])]);
        app(YandexPayService::class)->processWebhook(['event' => 'ORDER_STATUS_UPDATED', 'order' => ['orderId' => $payment->provider_payment_id, 'paymentStatus' => 'CAPTURED']]);
        $this->assertNull($order->fresh()->topup_requested_at);
        $this->assertSame(1, $order->history()->where('description', 'like', 'Доплата 2 000,00 ₽ получена%')->count());

        $this->assertSame(Payment::STATUS_COMPLETED, $payment->fresh()->status);
        $this->assertSame(PaymentStatus::PAID, $order->fresh()->payment_status);
    }
}
