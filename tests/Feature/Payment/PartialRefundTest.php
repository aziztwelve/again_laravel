<?php

namespace Tests\Feature\Payment;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Client;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\User;
use App\Services\Notifications\Jobs\SendNotificationJob;
use App\Services\Order\OrderPaymentBalance;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Частичный возврат из карточки заказа (docs/tasks/order-edit-scenarios.md, п. 3.3):
 * CloudPayments через API, остальные провайдеры — отметка возврата, сделанного в кабинете.
 * Нужна БД — запускать на серверной копии.
 */
class PartialRefundTest extends TestCase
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
            'payment.providers.cloudpayment.api_url' => 'https://api.cloudpayments.ru',
        ]);
        // Сервис платежей собирается один раз из config: пересобираем с тестовыми настройками.
        app()->forgetInstance('payment');
        // Сообщения клиенту о возврате в этих тестах не отправляем: проверяем только, что они поставлены.
        Bus::fake([SendNotificationJob::class]);
        Sanctum::actingAs(User::factory()->create());
    }

    /**
     * Оплаченный заказ, сумму которого уже снизили до нуля: вся оплата «К возврату». Для проверок самого возврата
     * (сервер возвращает разницу только при «К возврату», а без разницы — лишь компенсацию у отгруженного заказа).
     */
    private function orderToRefund(float $paid, string $provider = 'cloudpayment'): array
    {
        [$order, $payment] = $this->paidOrder($paid, $provider);
        $order->update(['total_amount' => 0]);

        return [$order->fresh(), $payment];
    }

    private function paidOrder(float $total, string $provider = 'cloudpayment', ?float $paid = null): array
    {
        $order = Order::factory()->create([
            'status' => OrderStatus::PROCESSING,
            'payment_status' => PaymentStatus::PAID,
            'total_amount' => $total,
        ]);
        $payment = Payment::create([
            'order_id' => $order->id, 'provider' => $provider, 'amount' => $paid ?? $total, 'currency' => 'RUB',
            'status' => Payment::STATUS_COMPLETED, 'provider_payment_id' => '9001',
        ]);

        return [$order, $payment];
    }

    /** Возврат принят и сразу подтверждён (карта): CloudPayments отвечает на проверку статуса «Completed». */
    private function fakeCloudPayments(int $refundTransactionId = 7001): void
    {
        Http::fake([
            'api.cloudpayments.ru/payments/refund' => Http::response([
                'Success' => true, 'Message' => null, 'Model' => ['TransactionId' => $refundTransactionId, 'Status' => 'Created'],
            ]),
            'api.cloudpayments.ru/payments/get' => Http::response([
                'Success' => true, 'Message' => null, 'Model' => ['TransactionId' => $refundTransactionId, 'Status' => 'Completed'],
            ]),
        ]);
    }

    private function webhook(array $payload)
    {
        $body = json_encode($payload);
        $signature = base64_encode(hash_hmac('sha256', $body, self::SECRET, true));

        return $this->call('POST', '/api/webhooks/cloudpayments/refund', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_CONTENT_HMAC' => $signature,
        ], $body);
    }

    public function test_partial_refund_through_api_keeps_the_payment_paid_and_settles_the_balance(): void
    {
        // Сценарий №1: заказ 3000 оплачен, промокод снизил итог до 2750, менеджер возвращает разницу 250.
        [$order, $payment] = $this->paidOrder(3000);
        $order->update(['total_amount' => 2750]);
        $this->fakeCloudPayments();

        $response = $this->postJson("/api/orders/{$order->id}/refunds", ['payment_id' => $payment->id, 'amount' => 250, 'reason' => 'Промокод']);

        $response->assertOk()->assertJsonPath('payment_balance.state', 'settled');
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/payments/refund')
            && (float) $request['Amount'] === 250.0
            && (string) $request['TransactionId'] === '9001'
            && $request->hasHeader('X-Request-ID'));

        $payment->refresh();
        $this->assertSame(Payment::STATUS_COMPLETED, $payment->status, 'частичный возврат не закрывает платёж');
        $refund = $payment->refunds()->first();
        $this->assertSame(250.0, (float) $refund->amount);
        $this->assertSame('cp-7001', $refund->provider_refund_id);
        $this->assertSame('api', $refund->source);
        $this->assertSame('Промокод', $refund->reason);
        $this->assertNotNull($refund->user_id);
        $this->assertSame(OrderStatus::PROCESSING, $order->fresh()->status, 'статус заказа не меняется');
        $this->assertSame(PaymentStatus::PAID, $order->fresh()->payment_status);
        $this->assertTrue($order->history()->where('description', 'like', 'Возврат 250,00 ₽%')->exists());
    }

    public function test_refund_cannot_exceed_what_is_left_on_the_payment(): void
    {
        [$order, $payment] = $this->orderToRefund(1000);
        $this->fakeCloudPayments();

        $this->postJson("/api/orders/{$order->id}/refunds", ['payment_id' => $payment->id, 'amount' => 600])->assertOk();
        $this->postJson("/api/orders/{$order->id}/refunds", ['payment_id' => $payment->id, 'amount' => 600])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Сумма возврата больше доступной по платежу: 400,00 ₽.');

        $this->assertSame(600.0, $payment->fresh()->refundedAmount());
        Http::assertSentCount(2); // возврат + проверка его статуса; второй запрос до банка не дошёл
    }

    public function test_refunding_the_rest_marks_the_payment_refunded(): void
    {
        [$order, $payment] = $this->orderToRefund(1000);
        $this->fakeCloudPayments();

        $this->postJson("/api/orders/{$order->id}/refunds", ['payment_id' => $payment->id, 'amount' => 1000])->assertOk();

        $this->assertSame(Payment::STATUS_REFUNDED, $payment->fresh()->status);
        $this->assertSame(0.0, $payment->fresh()->refundableAmount());
    }

    public function test_payment_from_another_order_is_not_found(): void
    {
        [, $payment] = $this->paidOrder(1000);
        $otherOrder = Order::factory()->create(['payment_status' => PaymentStatus::PAID]);
        $this->fakeCloudPayments();

        $this->postJson("/api/orders/{$otherOrder->id}/refunds", ['payment_id' => $payment->id, 'amount' => 100])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_provider_rejection_records_nothing(): void
    {
        [$order, $payment] = $this->orderToRefund(1000);
        Http::fake(['api.cloudpayments.ru/payments/refund' => Http::response(['Success' => false, 'Message' => 'Refund not allowed'])]);

        $this->postJson("/api/orders/{$order->id}/refunds", ['payment_id' => $payment->id, 'amount' => 100])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Платёжный провайдер отклонил возврат.');

        $this->assertSame(0, PaymentRefund::count());
    }

    public function test_robokassa_part_is_marked_manually_and_not_sent_to_the_provider(): void
    {
        [$order, $payment] = $this->orderToRefund(2000, 'robokassa');
        Http::fake();

        $this->postJson("/api/orders/{$order->id}/refunds", ['payment_id' => $payment->id, 'amount' => 300])
            ->assertStatus(422)
            ->assertJsonPath('manual_required', true);
        Http::assertNothingSent();

        $this->postJson("/api/orders/{$order->id}/refunds", ['payment_id' => $payment->id, 'amount' => 300, 'manual' => true, 'reason' => 'Вернули в кабинете'])
            ->assertOk()
            ->assertJsonPath('payment_balance.refunded', 300);

        Http::assertNothingSent();
        $refund = $payment->refunds()->first();
        $this->assertSame('manual', $refund->source);
        $this->assertSame(Payment::STATUS_COMPLETED, $payment->fresh()->status);
        $this->assertTrue($order->history()->where('description', 'like', '%отмечен вручную%')->exists());
    }

    public function test_webhook_for_the_refund_made_from_the_admin_does_not_double_it(): void
    {
        [$order, $payment] = $this->orderToRefund(1000);
        $payment->update(['provider_payment_id' => '9001']);
        $this->fakeCloudPayments(7001);
        $this->postJson("/api/orders/{$order->id}/refunds", ['payment_id' => $payment->id, 'amount' => 400])->assertOk();

        $this->webhook(['TransactionId' => 7001, 'PaymentTransactionId' => 9001, 'Amount' => 400, 'Currency' => 'RUB'])
            ->assertOk()->assertJsonPath('code', 0);

        $this->assertSame(1, $payment->refunds()->count());
        $this->assertSame(400.0, $payment->fresh()->refundedAmount());
    }

    public function test_webhook_records_a_refund_made_in_the_provider_cabinet(): void
    {
        [$order, $payment] = $this->paidOrder(1000);
        $payment->update(['provider_payment_id' => '9001']);

        $this->webhook(['TransactionId' => 7002, 'PaymentTransactionId' => 9001, 'Amount' => 250, 'Currency' => 'RUB'])->assertOk();
        $this->webhook(['TransactionId' => 7002, 'PaymentTransactionId' => 9001, 'Amount' => 250, 'Currency' => 'RUB'])->assertOk();

        $this->assertSame(1, $payment->refunds()->count(), 'повтор уведомления не задваивает возврат');
        $this->assertSame('webhook', $payment->refunds()->first()->source);
        $this->assertSame(Payment::STATUS_COMPLETED, $payment->fresh()->status);

        $this->webhook(['TransactionId' => 7003, 'PaymentTransactionId' => 9001, 'Amount' => 750, 'Currency' => 'RUB'])->assertOk();
        $this->assertSame(Payment::STATUS_REFUNDED, $payment->fresh()->status, 'вернулась вся сумма');
    }

    public function test_webhook_without_a_refund_id_adopts_the_api_record(): void
    {
        [$order, $payment] = $this->orderToRefund(1000);
        $payment->update(['provider_payment_id' => '9001']);
        Http::fake(['api.cloudpayments.ru/payments/refund' => Http::response(['Success' => true, 'Model' => []])]);
        $this->postJson("/api/orders/{$order->id}/refunds", ['payment_id' => $payment->id, 'amount' => 400])->assertOk();
        $this->assertNull($payment->refunds()->first()->provider_refund_id);

        $this->webhook(['TransactionId' => 7005, 'PaymentTransactionId' => 9001, 'Amount' => 400, 'Currency' => 'RUB'])->assertOk();

        $this->assertSame(1, $payment->refunds()->count());
        $this->assertSame('cp-7005', $payment->refunds()->first()->provider_refund_id);
    }

    public function test_cancel_payment_button_returns_only_what_is_left_and_moves_the_order_to_return(): void
    {
        [$order, $payment] = $this->orderToRefund(1000);
        // Два вызова API подряд: у каждого возврата свой номер транзакции, как у CloudPayments.
        Http::fake([
            'api.cloudpayments.ru/payments/refund' => Http::sequence()
                ->push(['Success' => true, 'Model' => ['TransactionId' => 7010]])
                ->push(['Success' => true, 'Model' => ['TransactionId' => 7011]]),
            'api.cloudpayments.ru/payments/get' => Http::response(['Success' => true, 'Model' => ['Status' => 'Completed']]),
        ]);
        $this->postJson("/api/orders/{$order->id}/refunds", ['payment_id' => $payment->id, 'amount' => 250])->assertOk();

        $this->postJson("/api/orders/{$order->id}/refund-payment")->assertOk();

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/payments/refund') && (float) $request['Amount'] === 750.0);
        $this->assertSame(Payment::STATUS_REFUNDED, $payment->fresh()->status);
        $this->assertSame(1000.0, $payment->fresh()->refundedAmount());
        $this->assertSame(OrderStatus::RETURN_PAYMENT, $order->fresh()->status);
    }

    public function test_repeated_webhook_for_an_already_refunded_payment_does_not_double_the_refund(): void
    {
        // Платёж возвращён до учёта частичных возвратов: на нём одна запись legacy на полную сумму.
        [$order, $payment] = $this->paidOrder(1000);
        $payment->update(['provider_payment_id' => '9001', 'status' => Payment::STATUS_REFUNDED]);
        PaymentRefund::create(['payment_id' => $payment->id, 'order_id' => $order->id, 'amount' => 1000, 'source' => 'legacy']);

        $this->webhook(['TransactionId' => 7020, 'PaymentTransactionId' => 9001, 'Amount' => 1000, 'Currency' => 'RUB'])->assertOk();

        $this->assertSame(1, $payment->refunds()->count());
        $balance = app(OrderPaymentBalance::class)->forOrder($order->fresh());
        $this->assertSame(1000.0, $balance['refunded']);
        $this->assertSame(0.0, $balance['net_paid']);
    }

    public function test_refunded_payment_without_rows_still_counts_as_fully_refunded(): void
    {
        [$order, $payment] = $this->paidOrder(1000);
        $payment->update(['status' => Payment::STATUS_REFUNDED]);

        $balance = app(OrderPaymentBalance::class)->forOrder($order->fresh());

        $this->assertSame(1000.0, $balance['refunded']);
        $this->assertSame(0.0, $balance['net_paid']);
    }

    public function test_balance_uses_all_payments_and_refunds(): void
    {
        // Заказ 5000: оплата 3000 и доплата 2000, потом из второго платежа вернули 500.
        [$order, $first] = $this->paidOrder(5000, 'cloudpayment', 3000);
        $second = Payment::create([
            'order_id' => $order->id, 'provider' => 'cloudpayment', 'amount' => 2000, 'currency' => 'RUB',
            'status' => Payment::STATUS_COMPLETED, 'provider_payment_id' => '9002',
        ]);
        PaymentRefund::create(['payment_id' => $second->id, 'order_id' => $order->id, 'amount' => 500, 'source' => 'manual']);

        $balance = app(OrderPaymentBalance::class)->forOrder($order->fresh());

        $this->assertSame(5000.0, $balance['paid']);
        $this->assertSame(500.0, $balance['refunded']);
        $this->assertSame(500.0, $balance['balance'], 'после возврата 500 клиенту снова доплачивать 500');
        $this->assertSame('to_pay', $balance['state']);
    }

    // === Сообщение клиенту о возврате (Q10) ===

    private function withClient(Order $order, string $email = 'client-refund@example.com', string $number = '4242'): Order
    {
        $client = Client::create(['email' => $email]);
        $order->update(['client_id' => $client->id, 'order_number' => $number]);

        return $order->fresh();
    }

    public function test_client_gets_one_short_message_with_the_refunded_amount(): void
    {
        [$order, $payment] = $this->orderToRefund(3000);
        $order = $this->withClient($order);
        $this->fakeCloudPayments();

        $this->postJson("/api/orders/{$order->id}/refunds", ['payment_id' => $payment->id, 'amount' => 250, 'reason' => 'Служебная причина'])->assertOk();

        Bus::assertDispatchedTimes(SendNotificationJob::class, 1);
        Bus::assertDispatched(SendNotificationJob::class, function (SendNotificationJob $job) {
            $properties = (array) $job;
            $message = collect($properties)->first(fn ($value, $key) => str_ends_with((string) $key, 'message'));
            $data = collect($properties)->first(fn ($value, $key) => str_ends_with((string) $key, 'data'));

            return str_contains($message, 'оформили возврат 250 ₽') && str_contains($message, '№4242')
                && ! str_contains($message, 'Служебная причина')
                && $data['type'] === 'order_refund'
                && str_contains($data['html'], '250 ₽');
        });
    }

    public function test_repeated_webhook_and_manual_mark_notify_once_per_refund(): void
    {
        [$order, $payment] = $this->orderToRefund(3000);
        $order = $this->withClient($order);
        $payment->update(['provider_payment_id' => '9001']);

        $this->webhook(['TransactionId' => 7030, 'PaymentTransactionId' => 9001, 'Amount' => 100, 'Currency' => 'RUB'])->assertOk();
        $this->webhook(['TransactionId' => 7030, 'PaymentTransactionId' => 9001, 'Amount' => 100, 'Currency' => 'RUB'])->assertOk();
        Bus::assertDispatchedTimes(SendNotificationJob::class, 1);

        [$robokassaOrder, $robokassaPayment] = $this->orderToRefund(2000, 'robokassa');
        $robokassaOrder = $this->withClient($robokassaOrder, 'client-robokassa@example.com', '4243');
        $this->postJson("/api/orders/{$robokassaOrder->id}/refunds", ['payment_id' => $robokassaPayment->id, 'amount' => 300, 'manual' => true])->assertOk();
        Bus::assertDispatchedTimes(SendNotificationJob::class, 2);
    }

    public function test_refunds_carried_over_from_the_old_scheme_and_a_disabled_setting_send_nothing(): void
    {
        [$order, $payment] = $this->paidOrder(1000);
        $order = $this->withClient($order);

        app(\App\Services\Payment\PaymentRefundService::class)->record($payment, 1000, PaymentRefund::SOURCE_LEGACY);
        Bus::assertNothingDispatched();

        config(['order_notifications.refund.enabled' => false]);
        [$other, $otherPayment] = $this->paidOrder(1000);
        $other = $this->withClient($other, 'other-client@example.com', '4244');
        app(\App\Services\Payment\PaymentRefundService::class)->record($otherPayment, 100, PaymentRefund::SOURCE_MANUAL);
        Bus::assertNothingDispatched();
    }

    public function test_order_without_contacts_is_refunded_without_a_message(): void
    {
        [$order, $payment] = $this->orderToRefund(1000);
        $this->fakeCloudPayments();

        $this->postJson("/api/orders/{$order->id}/refunds", ['payment_id' => $payment->id, 'amount' => 100])->assertOk();

        $this->assertSame(1, $payment->refunds()->count());
        Bus::assertNothingDispatched();
    }

    // === Полный возврат «Отменить оплату» и итог возврата из уведомления ===

    public function test_cancel_payment_for_a_provider_that_only_marks_the_payment_records_the_refund_and_notifies(): void
    {
        config(['payment.providers.robokassa.class' => FakeMarkingRefundProvider::class]);
        app()->forgetInstance('payment');
        [$order, $payment] = $this->paidOrder(2000, 'robokassa');
        $order = $this->withClient($order, 'client-cancel@example.com', '4250');

        $this->postJson("/api/orders/{$order->id}/refund-payment")->assertOk();

        $refund = $payment->refunds()->first();
        $this->assertNotNull($refund, 'возврат записан, хотя провайдер только пометил платёж');
        $this->assertSame(2000.0, (float) $refund->amount);
        $this->assertSame('api', $refund->source);
        $this->assertSame('Отмена оплаты', $refund->reason);
        $this->assertSame(Payment::STATUS_REFUNDED, $payment->fresh()->status);
        $this->assertSame(OrderStatus::RETURN_PAYMENT, $order->fresh()->status);
        Bus::assertDispatchedTimes(SendNotificationJob::class, 1);
    }

    public function test_cancel_payment_through_cloudpayments_is_not_recorded_twice(): void
    {
        [$order, $payment] = $this->paidOrder(1000);
        $this->fakeCloudPayments(7050);

        $this->postJson("/api/orders/{$order->id}/refund-payment")->assertOk();

        $this->assertSame(1, $payment->refunds()->count());
        $this->assertSame(1000.0, $payment->fresh()->refundedAmount());
    }

    public function test_provider_notification_about_a_recorded_refund_is_kept_on_the_record(): void
    {
        [$order, $payment] = $this->orderToRefund(1000);
        $payment->update(['provider_payment_id' => '9001']);
        $this->fakeCloudPayments(7060);
        $this->postJson("/api/orders/{$order->id}/refunds", ['payment_id' => $payment->id, 'amount' => 300])->assertOk();

        $this->webhook(['TransactionId' => 7060, 'PaymentTransactionId' => 9001, 'Amount' => 300, 'Currency' => 'RUB', 'Status' => 'Completed'])->assertOk();

        $refund = $payment->refunds()->first();
        $this->assertSame(1, $payment->refunds()->count());
        $this->assertSame('Completed', data_get($refund->provider_data, 'refund_webhook.Status'), 'итог возврата из уведомления сохранён');
        $this->assertNotNull(data_get($refund->provider_data, 'refund'), 'ответ API тоже на месте');
    }

    // === Компенсация у отгруженного заказа (сумму уже не поменять) ===

    public function test_shipped_order_can_compensate_the_client_without_becoming_a_debt(): void
    {
        [$order, $payment] = $this->paidOrder(3000);
        $order->update(['status' => OrderStatus::SHIPPED]);
        $this->fakeCloudPayments(7070);

        $this->postJson("/api/orders/{$order->id}/refunds", ['payment_id' => $payment->id, 'amount' => 250, 'reason' => 'Не применился промокод'])
            ->assertOk()
            ->assertJsonPath('payment_balance.state', 'settled')
            ->assertJsonPath('payment_balance.compensated', 250)
            ->assertJsonPath('payment_balance.refunded', 0);

        $refund = $payment->refunds()->first();
        $this->assertSame('compensation', $refund->kind);
        $this->assertSame(Payment::STATUS_COMPLETED, $payment->fresh()->status);
        $this->assertSame(OrderStatus::SHIPPED, $order->fresh()->status);
        $this->assertTrue($order->history()->where('description', 'like', 'Компенсация клиенту 250,00 ₽%')->exists());
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/payments/refund') && (float) $request['Amount'] === 250.0);
    }

    public function test_compensation_needs_a_reason_and_a_locked_order(): void
    {
        [$order, $payment] = $this->paidOrder(3000);
        Http::fake();

        $this->postJson("/api/orders/{$order->id}/refunds", ['payment_id' => $payment->id, 'amount' => 250, 'reason' => 'x'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Клиенту нечего возвращать: сначала измените сумму заказа (промокод, цена, состав), тогда появится «К возврату».');

        $order->update(['status' => OrderStatus::DELIVERED]);
        $this->postJson("/api/orders/{$order->id}/refunds", ['payment_id' => $payment->id, 'amount' => 250, 'reason' => '  '])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Укажите причину компенсации: она попадёт в историю заказа.');

        Http::assertNothingSent();
        $this->assertSame(0, $payment->refunds()->count());
    }

    public function test_refund_of_the_difference_stays_a_balance_refund(): void
    {
        [$order, $payment] = $this->paidOrder(3000);
        $order->update(['total_amount' => 2750]);
        $this->fakeCloudPayments(7080);

        $this->postJson("/api/orders/{$order->id}/refunds", ['payment_id' => $payment->id, 'amount' => 250])->assertOk();

        $this->assertSame('balance', $payment->refunds()->first()->kind);
        $balance = app(OrderPaymentBalance::class)->forOrder($order->fresh());
        $this->assertSame(250.0, $balance['refunded']);
        $this->assertSame(0.0, $balance['compensated']);
        $this->assertSame('settled', $balance['state']);
    }

    public function test_robokassa_compensation_is_marked_manually(): void
    {
        [$order, $payment] = $this->paidOrder(2000, 'robokassa');
        $order->update(['status' => OrderStatus::SHIPPED]);
        Http::fake();

        $this->postJson("/api/orders/{$order->id}/refunds", ['payment_id' => $payment->id, 'amount' => 300, 'manual' => true, 'reason' => 'Забытый промокод'])
            ->assertOk()
            ->assertJsonPath('payment_balance.compensated', 300)
            ->assertJsonPath('payment_balance.state', 'settled');
        Http::assertNothingSent();
    }
}

/** Провайдер, который при возврате только помечает платёж возвращённым (так делают Robokassa, ЮKassa, Яндекс Пэй). */
class FakeMarkingRefundProvider extends \App\Services\Payment\AbstractPaymentProvider
{
    public static function getProviderCode(): string
    {
        return 'robokassa';
    }

    public function initializePayment(\App\DTOs\PaymentDTO $paymentDTO): array
    {
        return [];
    }

    public function processPayment(array $data): Payment
    {
        throw new \RuntimeException('not used');
    }

    public function checkPaymentStatus(Payment $payment): string
    {
        return $payment->status;
    }

    public function refundPayment(Payment $payment, ?float $amount = null): bool
    {
        $payment->update(['status' => Payment::STATUS_REFUNDED]);

        return true;
    }
}
