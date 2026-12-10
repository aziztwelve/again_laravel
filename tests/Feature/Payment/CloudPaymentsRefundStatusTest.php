<?php

namespace Tests\Feature\Payment;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Client;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\Task;
use App\Models\TaskPriority;
use App\Models\TaskStatus;
use App\Models\User;
use App\Services\Notifications\Jobs\SendNotificationJob;
use App\Services\Payment\PaymentRefundService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Возврат CloudPayments принят, но банк ещё не подтвердил его (СБП асинхронный). Заказ 40698, 2026-12-04: ответ API
 * «принято», потом банк отказал, а мы записали возврат выполненным, пометили платёж «Возвращён» и написали клиенту.
 * Теперь возврат выполнен только после подтверждения. Нужна БД — запускать на серверной копии.
 */
class CloudPaymentsRefundStatusTest extends TestCase
{
    use DatabaseTransactions;

    private const SECRET = 'test-secret';

    /** Что CloudPayments отвечает сейчас: меняется по ходу теста (первая заглушка Http::fake побеждает, повторный fake её не заменит). */
    private array $statusModel = [];
    private int $refundTransactionId = 7001;
    private string $acceptedStatus = 'Pending';
    private bool $faked = false;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'payment.providers.cloudpayment.enabled' => true,
            'payment.providers.cloudpayment.public_id' => 'pk_test_terminal',
            'payment.providers.cloudpayment.api_secret' => self::SECRET,
            'payment.providers.cloudpayment.api_url' => 'https://api.cloudpayments.ru',
        ]);
        app()->forgetInstance('payment');
        Bus::fake([SendNotificationJob::class]);
        Http::preventStrayRequests();
        Sanctum::actingAs(User::factory()->create());

        TaskStatus::firstOrCreate(['slug' => 'novyi'], ['name' => 'Новый', 'color' => '#111111', 'order' => 1, 'is_default' => false]);
        TaskPriority::firstOrCreate(['slug' => 'vysokii'], ['name' => 'Высокий', 'color' => '#111111', 'level' => 2]);
    }

    /** Заказ 5580 ₽, оплаченный через СБП и уже уменьшенный до нуля: вся оплата «К возврату». */
    private function orderToRefund(float $paid = 5580.0): array
    {
        $order = Order::factory()->create([
            'status' => OrderStatus::PROCESSING, 'payment_status' => PaymentStatus::PAID, 'total_amount' => 0,
            'order_number' => '40698',
        ]);
        $client = Client::create(['email' => 'client-sbp@example.com']);
        $order->update(['client_id' => $client->id]);
        $payment = Payment::create([
            'order_id' => $order->id, 'provider' => 'cloudpayment', 'amount' => $paid, 'currency' => 'RUB',
            'status' => Payment::STATUS_COMPLETED, 'provider_payment_id' => '9001',
        ]);

        return [$order->fresh(), $payment];
    }

    /** Ответы CloudPayments: возврат принят (как отвечал СБП), а итог по номеру транзакции возврата — $statusModel. */
    private function fakeCloudPayments(array $statusModel, int $refundTransactionId = 7001, string $acceptedStatus = 'Pending'): void
    {
        $this->statusModel = $statusModel;
        $this->refundTransactionId = $refundTransactionId;
        $this->acceptedStatus = $acceptedStatus;

        if ($this->faked) {
            return;
        }
        $this->faked = true;

        Http::fake([
            'api.cloudpayments.ru/payments/refund' => fn () => Http::response([
                'Success' => true, 'Message' => null,
                'Model' => ['TransactionId' => $this->refundTransactionId, 'Status' => $this->acceptedStatus, 'StatusCode' => 6],
            ]),
            // Для отклонённой операции CloudPayments отвечает Success:false, но Model есть.
            'api.cloudpayments.ru/payments/get' => fn () => Http::response([
                'Success' => ($this->statusModel['Status'] ?? '') === 'Completed', 'Message' => null,
                'Model' => ['TransactionId' => $this->refundTransactionId] + $this->statusModel,
            ]),
        ]);
    }

    private function refund(Order $order, Payment $payment, float $amount = 5580.0)
    {
        return $this->postJson("/api/orders/{$order->id}/refunds", ['payment_id' => $payment->id, 'amount' => $amount, 'reason' => 'Клиент вернул товар']);
    }

    private function webhook(array $payload)
    {
        $body = json_encode($payload);

        return $this->call('POST', '/api/webhooks/cloudpayments/refund', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_CONTENT_HMAC' => base64_encode(hash_hmac('sha256', $body, self::SECRET, true)),
        ], $body);
    }

    private function sync(): array
    {
        return app(PaymentRefundService::class)->syncPendingRefunds();
    }

    public function test_sbp_refund_accepted_by_the_api_is_not_a_refund_until_the_bank_confirms(): void
    {
        [$order, $payment] = $this->orderToRefund();
        $this->fakeCloudPayments(['Status' => 'Pending', 'StatusCode' => 6]);

        $this->refund($order, $payment)
            ->assertOk()
            ->assertJsonPath('refund_status', 'pending')
            ->assertJsonPath('payment_balance.refunded', 0)
            ->assertJsonPath('payment_balance.refund_pending', 5580)
            ->assertJsonPath('payment_balance.state', 'to_refund')
            ->assertJsonPath('refundable_payments', []);

        $refund = $payment->refunds()->firstOrFail();
        $this->assertSame(PaymentRefund::STATUS_PENDING, $refund->status);
        $this->assertSame('cp-7001', $refund->provider_refund_id);
        $this->assertSame(Payment::STATUS_COMPLETED, $payment->fresh()->status, 'платёж остаётся «Оплачен», пока банк не подтвердил');
        $this->assertTrue($order->history()->where('description', 'like', '%отправлен в банк, ждём подтверждения%')->exists());
        Bus::assertNotDispatched(SendNotificationJob::class);

        // Второй клик не отправляет деньги повторно и объясняет почему.
        $this->refund($order, $payment)->assertStatus(422)
            ->assertJsonPath('message', fn ($text) => str_contains($text, 'уже отправлен в банк и ждёт подтверждения'));
        Http::assertSentCount(2); // refund + проверка статуса, второй клик до банка не дошёл
    }

    public function test_confirmation_closes_the_refund_and_tells_the_client_once(): void
    {
        [$order, $payment] = $this->orderToRefund();
        $this->fakeCloudPayments(['Status' => 'Pending', 'StatusCode' => 6]);
        $this->refund($order, $payment)->assertOk();

        $this->fakeCloudPayments(['Status' => 'Completed', 'StatusCode' => 3, 'Reason' => 'Approved']);
        $result = $this->sync();
        $this->sync();

        $this->assertSame(1, $result['completed']);
        $this->assertSame(PaymentRefund::STATUS_COMPLETED, $payment->refunds()->first()->status);
        $this->assertSame(Payment::STATUS_REFUNDED, $payment->fresh()->status);
        $this->assertTrue($order->history()->where('description', 'like', '%подтверждён банком%')->exists());
        Bus::assertDispatchedTimes(SendNotificationJob::class, 1);
    }

    public function test_bank_decline_found_by_the_schedule_returns_the_money_state_and_alerts_managers(): void
    {
        [$order, $payment] = $this->orderToRefund();
        $this->fakeCloudPayments(['Status' => 'Pending', 'StatusCode' => 6]);
        $this->refund($order, $payment)->assertOk();

        $this->fakeCloudPayments(['Status' => 'Declined', 'StatusCode' => 5, 'Reason' => 'SystemError', 'CardHolderMessage' => 'Повторите попытку позже']);
        $result = $this->sync();

        $this->assertSame(1, $result['declined']);
        $refund = $payment->refunds()->first();
        $this->assertSame(PaymentRefund::STATUS_DECLINED, $refund->status);
        $this->assertSame('Повторите попытку позже (SystemError)', $refund->failure_reason);
        $this->assertSame(Payment::STATUS_COMPLETED, $payment->fresh()->status);
        $this->assertSame(5580.0, $payment->fresh()->refundableAmount(), 'платёж снова можно возвращать');
        $this->assertTrue($order->history()->where('description', 'like', 'Банк отклонил возврат 5 580,00 ₽%Повторите попытку позже%')->exists());

        $task = Task::where('order_id', $order->id)->firstOrFail();
        $this->assertStringContainsString('Возврат не прошёл: заказ №40698', $task->title);
        Bus::assertNotDispatched(SendNotificationJob::class);

        $balance = $this->getJson("/api/orders/{$order->id}/view")->assertOk()->json('payment_balance');
        $this->assertSame(0, (int) $balance['refunded']);
        $this->assertSame(5580.0, (float) $balance['refund_declined']['amount']);
        $this->assertTrue($balance['refund_declined']['retry_available']);
        $this->assertSame('to_refund', $balance['state']);
    }

    public function test_decline_that_comes_back_at_once_is_shown_to_the_manager_without_a_task(): void
    {
        [$order, $payment] = $this->orderToRefund();
        $this->fakeCloudPayments(['Status' => 'Declined', 'StatusCode' => 5, 'Reason' => 'SystemError', 'CardHolderMessage' => 'Повторите попытку позже']);

        $this->refund($order, $payment)->assertStatus(422)
            ->assertJsonPath('message', fn ($text) => str_contains($text, 'Банк отклонил возврат, деньги клиенту не вернулись')
                && str_contains($text, 'Повторите попытку позже (SystemError)'));

        $this->assertSame(PaymentRefund::STATUS_DECLINED, $payment->refunds()->first()->status);
        $this->assertSame(Payment::STATUS_COMPLETED, $payment->fresh()->status);
        $this->assertSame(0, Task::where('order_id', $order->id)->count());
        Bus::assertNotDispatched(SendNotificationJob::class);
    }

    public function test_card_refund_confirmed_at_once_works_as_before(): void
    {
        // У карт в ответе API стоит «Created», а проверка статуса сразу отвечает «Completed».
        [$order, $payment] = $this->orderToRefund(3000.0);
        $this->fakeCloudPayments(['Status' => 'Completed', 'StatusCode' => 3], 7002, 'Created');

        $this->refund($order, $payment, 3000)->assertOk()
            ->assertJsonPath('refund_status', 'completed')
            ->assertJsonPath('message', 'Возврат выполнен')
            ->assertJsonPath('payment_balance.refunded', 3000);

        $this->assertSame(Payment::STATUS_REFUNDED, $payment->fresh()->status);
        Bus::assertDispatchedTimes(SendNotificationJob::class, 1);
    }

    public function test_payment_marked_refunded_by_the_old_scheme_is_reopened_when_the_bank_declined(): void
    {
        // Состояние заказа 40698 до исправления: возврат записан выполненным, платёж «Возвращён».
        [$order, $payment] = $this->orderToRefund();
        $payment->update(['status' => Payment::STATUS_REFUNDED]);
        $refund = PaymentRefund::create([
            'payment_id' => $payment->id, 'order_id' => $order->id, 'amount' => 5580, 'source' => 'api', 'provider_refund_id' => 'cp-7001',
            'status' => PaymentRefund::STATUS_COMPLETED,
        ]);
        // Исправление данных: возврат снова «в обработке», дальше его проверяет обычная синхронизация.
        $refund->update(['status' => PaymentRefund::STATUS_PENDING]);
        $this->fakeCloudPayments(['Status' => 'Declined', 'StatusCode' => 5, 'Reason' => 'SystemError', 'CardHolderMessage' => 'Повторите попытку позже']);

        $this->sync();

        $this->assertSame(PaymentRefund::STATUS_DECLINED, $refund->fresh()->status);
        $this->assertSame(Payment::STATUS_COMPLETED, $payment->fresh()->status);
        $this->assertSame(5580.0, $payment->fresh()->refundableAmount());
    }

    public function test_retry_after_a_decline_gets_a_new_idempotency_key(): void
    {
        [$order, $payment] = $this->orderToRefund();
        $this->fakeCloudPayments(['Status' => 'Declined', 'StatusCode' => 5, 'Reason' => 'SystemError']);
        $this->refund($order, $payment)->assertStatus(422);

        $this->fakeCloudPayments(['Status' => 'Pending', 'StatusCode' => 6], 7003);
        $this->refund($order, $payment)->assertOk()->assertJsonPath('refund_status', 'pending');

        $keys = Http::recorded(fn (Request $request) => str_contains($request->url(), '/payments/refund'))
            ->map(fn (array $pair) => $pair[0]->header('X-Request-ID')[0])->values();
        $this->assertCount(2, $keys);
        $this->assertNotSame($keys[0], $keys[1], 'повтор после отказа банка не должен получить ответ первой попытки');
    }

    public function test_refund_notification_confirms_a_pending_refund_without_duplicates(): void
    {
        [$order, $payment] = $this->orderToRefund();
        $this->fakeCloudPayments(['Status' => 'Pending', 'StatusCode' => 6]);
        $this->refund($order, $payment)->assertOk();

        $this->webhook(['TransactionId' => 7001, 'PaymentTransactionId' => 9001, 'Amount' => 5580, 'Currency' => 'RUB'])->assertOk();
        $this->webhook(['TransactionId' => 7001, 'PaymentTransactionId' => 9001, 'Amount' => 5580, 'Currency' => 'RUB'])->assertOk();

        $this->assertSame(1, $payment->refunds()->count());
        $this->assertSame(PaymentRefund::STATUS_COMPLETED, $payment->refunds()->first()->status);
        $this->assertSame(Payment::STATUS_REFUNDED, $payment->fresh()->status);
        Bus::assertDispatchedTimes(SendNotificationJob::class, 1);
    }

    public function test_refund_made_in_the_cabinet_after_a_decline_is_recorded_and_reported_to_the_client(): void
    {
        [$order, $payment] = $this->orderToRefund();
        $this->fakeCloudPayments(['Status' => 'Pending', 'StatusCode' => 6]);
        $this->refund($order, $payment)->assertOk();
        $this->fakeCloudPayments(['Status' => 'Declined', 'StatusCode' => 5, 'Reason' => 'SystemError']);
        $this->sync();

        // Менеджер вернул деньги в кабинете CloudPayments: уведомление с другим номером транзакции возврата.
        $this->webhook(['TransactionId' => 7100, 'PaymentTransactionId' => 9001, 'Amount' => 5580, 'Currency' => 'RUB'])->assertOk();

        $this->assertSame(5580.0, $payment->fresh()->refundedAmount());
        $this->assertSame(Payment::STATUS_REFUNDED, $payment->fresh()->status);
        $this->assertSame(['declined', 'completed'], $payment->refunds()->orderBy('id')->pluck('status')->all());
        Bus::assertDispatchedTimes(SendNotificationJob::class, 1);
    }

    public function test_refund_unconfirmed_for_three_days_is_reported_once(): void
    {
        [$order, $payment] = $this->orderToRefund();
        $this->fakeCloudPayments(['Status' => 'Pending', 'StatusCode' => 6]);
        $this->refund($order, $payment)->assertOk();
        $payment->refunds()->update(['created_at' => now()->subDays(4)]);

        $first = $this->sync();
        $second = $this->sync();

        $this->assertSame(1, $first['stuck']);
        $this->assertSame(0, $second['stuck']);
        $this->assertSame(1, Task::where('order_id', $order->id)->where('title', 'like', 'Возврат завис%')->count());
        $this->assertSame(PaymentRefund::STATUS_PENDING, $payment->refunds()->first()->status, 'зависший возврат остаётся в обработке');
    }

    public function test_status_check_failure_keeps_the_refund_pending(): void
    {
        [$order, $payment] = $this->orderToRefund();
        Http::fake([
            'api.cloudpayments.ru/payments/refund' => Http::response(['Success' => true, 'Model' => ['TransactionId' => 7001, 'Status' => 'Pending']]),
            'api.cloudpayments.ru/payments/get' => Http::response('boom', 500),
        ]);

        $this->refund($order, $payment)->assertOk()->assertJsonPath('refund_status', 'pending');
        $this->assertSame(['pending' => 1], array_filter($this->sync()));
        $this->assertSame(Payment::STATUS_COMPLETED, $payment->fresh()->status);
    }

    public function test_closed_order_shows_the_declined_refund_and_can_retry_with_cancel_payment(): void
    {
        // Заказ 40698: статус «Возврат оплаты», платёж «Оплачен», последний возврат отклонён банком.
        [$order, $payment] = $this->orderToRefund();
        $order->update(['status' => OrderStatus::RETURN_PAYMENT, 'total_amount' => 5580]);
        PaymentRefund::create([
            'payment_id' => $payment->id, 'order_id' => $order->id, 'amount' => 5580, 'source' => 'api', 'provider_refund_id' => 'cp-6000',
            'status' => PaymentRefund::STATUS_DECLINED, 'failure_reason' => 'Повторите попытку позже (SystemError)',
        ]);

        $balance = $this->getJson("/api/orders/{$order->id}/view")->assertOk()->json('payment_balance');
        $this->assertSame('none', $balance['state']);
        $this->assertSame(5580.0, (float) $balance['paid']);
        $this->assertSame(0, (int) $balance['refunded']);
        $this->assertTrue($balance['refund_declined']['retry_available']);

        $this->fakeCloudPayments(['Status' => 'Pending', 'StatusCode' => 6], 7004);
        $this->postJson("/api/orders/{$order->id}/refund-payment")->assertOk()
            ->assertJsonPath('refund_status', 'pending')
            ->assertJsonPath('message', fn ($text) => str_contains($text, 'ждёт подтверждения'));
        $this->assertSame(OrderStatus::RETURN_PAYMENT, $order->fresh()->status);

        $after = $this->getJson("/api/orders/{$order->id}/view")->json('payment_balance');
        $this->assertNull($after['refund_declined'], 'новая попытка перекрывает прежний отказ');
        $this->assertSame(5580.0, (float) $after['refund_pending']);
        $this->postJson("/api/orders/{$order->id}/refund-payment")->assertStatus(422)
            ->assertJsonPath('message', fn ($text) => str_contains($text, 'уже отправлен в банк'));
    }

    public function test_declined_refund_does_not_count_as_returned_money(): void
    {
        [$order, $payment] = $this->orderToRefund(1000.0);
        PaymentRefund::create(['payment_id' => $payment->id, 'order_id' => $order->id, 'amount' => 1000, 'source' => 'api', 'status' => PaymentRefund::STATUS_DECLINED]);
        PaymentRefund::create(['payment_id' => $payment->id, 'order_id' => $order->id, 'amount' => 400, 'source' => 'api', 'status' => PaymentRefund::STATUS_PENDING]);

        $this->assertSame(0.0, $payment->refundedAmount());
        $this->assertSame(400.0, $payment->pendingRefundAmount());
        $this->assertSame(600.0, $payment->refundableAmount());
    }

    public function test_sync_command_runs_and_reports(): void
    {
        [$order, $payment] = $this->orderToRefund();
        $this->fakeCloudPayments(['Status' => 'Pending', 'StatusCode' => 6]);
        $this->refund($order, $payment)->assertOk();
        $this->fakeCloudPayments(['Status' => 'Completed', 'StatusCode' => 3]);

        $this->artisan('cloudpayments:sync-refunds')
            ->expectsOutput('Возвраты: подтверждено 1, отклонено 0, ещё в обработке 0, зависло 0.')
            ->assertExitCode(0);
    }
}
