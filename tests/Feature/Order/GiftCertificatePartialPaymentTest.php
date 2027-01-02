<?php

namespace Tests\Feature\Order;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Client;
use App\Models\GiftCard\GiftCard;
use App\Models\Order;
use App\Models\Product;
use App\Services\Notifications\OrderMessageBuilder;
use App\Services\Order\OrderCreationService;
use App\Services\Order\OrderUpdateService;
use App\Services\Payment\RobokassaService;
use App\Services\Payment\YandexPayService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Сценарий №2: товар дороже сертификата, клиент доплачивает остаток. */
class GiftCertificatePartialPaymentTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        config([
            'payment.providers.cloudpayment.enabled' => true,
            'payment.providers.cloudpayment.public_id' => 'pk_test',
            'payment.providers.robokassa.receipt_vat' => 5,
            'payment.providers.yandexpay.enabled' => true,
            'payment.providers.yandexpay.env' => 'sandbox',
            'payment.providers.yandexpay.merchant_id' => 'merchant-test',
            'payment.providers.yandexpay.api_key' => 'merchant-test',
            'payment.providers.yandexpay.api_url' => 'https://yandex-pay.test',
            'payment.providers.yandexpay.receipt_tax' => 8,
        ]);
    }

    private function card(float $balance = 10000): GiftCard
    {
        return GiftCard::create([
            'code' => strtoupper(substr(md5(uniqid('', true)), 0, 12)), 'nominal' => $balance, 'balance' => $balance,
            'type' => GiftCard::TYPE_ELECTRONIC, 'status' => GiftCard::STATUS_ACTIVE, 'sender_name' => 'Тест',
            'delivery_channel' => 'email',
        ]);
    }

    /** Заказ через чекаут: товар 10 120 ₽, сертификат 10 000 ₽. */
    private function order(GiftCard $card, string $paymentMethod = 'card_ru'): Order
    {
        $product = Product::create([
            'name' => 'Товар '.uniqid(), 'price' => 5060, 'currency' => 'RUB', 'vat' => 5,
            'is_active' => true, 'has_variants' => false, 'stock_quantity' => 100,
        ]);

        $response = $this->postJson('/api/public/orders', [
            'user' => ['first_name' => 'Анна', 'last_name' => 'Тестова', 'phone' => '+79990000000', 'email' => 'buyer@example.com'],
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'price' => 5060]],
            'gift_card_code' => $card->code,
            'payment_method' => $paymentMethod,
            'delivery_address' => ['country' => 'Россия', 'city' => 'Москва', 'address' => 'Тестовая, 1'],
            'privacy_policy_accepted' => true, 'personal_data_consent' => true, 'oferta_accepted' => true,
        ])->assertStatus(201);

        return Order::findOrFail($response->json('order.id'));
    }

    public function test_prices_stay_and_only_the_rest_is_payable(): void
    {
        $card = $this->card();
        $order = $this->order($card);

        $this->assertEquals(5060, $order->items()->first()->price);
        $this->assertEquals(10000, $order->gift_card_amount);
        $this->assertEquals(120, $order->total_amount);
        $this->assertEquals(0, $card->fresh()->balance);

        $this->getJson("/api/public/orders/{$order->view_token}")->assertOk()
            ->assertJsonFragment(['gift_card_amount' => 10000, 'total_amount' => 120]);
    }

    public function test_cloudpayments_asks_for_the_rest_and_splits_the_receipt(): void
    {
        $order = $this->order($this->card());

        $payment = $this->postJson("/api/public/orders/{$order->view_token}/cloudpayments/intent")->assertOk()->json('payment');

        $this->assertEquals(120, $payment['amount']);
        $this->assertEquals(10120, $payment['receipt']['items'][0]['amount']);
        $this->assertSame([1, 10, 5], [$payment['receipt']['items'][0]['method'], $payment['receipt']['items'][0]['object'], $payment['receipt']['items'][0]['vat']]);
        $this->assertEquals(['electronic' => 120, 'advancePayment' => 10000], $payment['receipt']['amounts']);
        $this->assertSame('buyer@example.com', $payment['receipt']['email']);
    }

    public function test_delivery_line_gets_the_same_marks(): void
    {
        $order = $this->order($this->card());
        $order->update(['delivery_cost' => 300]);
        $order->updateTotalAmount();

        $receipt = app(RobokassaService::class)->buildReceipt($order->fresh(), 420);
        foreach ($receipt['items'] as $item) {
            $this->assertSame(['full_prepayment', 'payment'], [$item['payment_method'], $item['payment_object']]);
        }
        $this->assertCount(2, $receipt['items']);
        $this->assertEquals([['type' => 1, 'sum' => 420], ['type' => 2, 'sum' => 10000]], $receipt['payments']);

        $cp = $this->postJson("/api/public/orders/{$order->view_token}/cloudpayments/intent")->assertOk()->json('payment.receipt');
        $this->assertSame([1, 10], [$cp['items'][1]['method'], $cp['items'][1]['object']]);
    }

    public function test_yandex_pay_gets_the_rest_and_the_marks(): void
    {
        Http::fake(['https://yandex-pay.test/*' => Http::response(['data' => ['paymentUrl' => 'https://sandbox.pay.yandex.ru/pay/x']])]);

        app(YandexPayService::class)->intent($this->order($this->card(), 'yandex_pay'));

        Http::assertSent(function (Request $request): bool {
            $cart = $request->data()['cart'];
            $this->assertEquals(['amount' => '120.00', 'externalAmount' => '10000.00'], $cart['total']);
            $this->assertSame(['tax' => 8, 'paymentMethodType' => 1, 'paymentSubjectType' => 10], $cart['items'][0]['receipt']);

            return true;
        });
    }

    public function test_paid_message_names_the_full_sum_and_both_parts(): void
    {
        $message = app(OrderMessageBuilder::class)->buildOrderPaid($this->order($this->card()))['message'];

        $this->assertStringContainsString('на сумму 10 120 ₽', $message);
        $this->assertStringContainsString('Сертификатом: 10 000 ₽, доплата: 120 ₽.', $message);
    }

    public function test_cancelling_returns_the_money_once_and_closes_the_payment_of_the_rest(): void
    {
        $card = $this->card();
        $order = $this->order($card);
        $service = app(OrderCreationService::class);

        $service->cancelOrder($order);
        $service->cancelOrder($order->fresh());

        $this->assertEquals(10000, $card->fresh()->balance);
        $this->assertFalse($order->fresh()->canAcceptPayment());
        $this->postJson("/api/public/orders/{$order->view_token}/cloudpayments/intent")->assertStatus(422);
    }

    public function test_manager_cancel_returns_the_money_and_reopening_takes_it_again(): void
    {
        $card = $this->card();
        $order = $this->order($card);
        $service = app(OrderUpdateService::class);

        $this->assertTrue($service->update($order->fresh(), ['status' => 'cancelled']));
        $this->assertEquals(10000, $card->fresh()->balance);

        $this->assertNull($service->compositionLockedReason($order->fresh(), ['status' => 'new']));
        $this->assertTrue($service->update($order->fresh(), ['status' => 'new']));
        $this->assertEquals(0, $card->fresh()->balance);
        $this->assertTrue($order->fresh()->canAcceptPayment());
    }

    public function test_an_order_cannot_be_reopened_when_the_certificate_was_spent_elsewhere(): void
    {
        $card = $this->card();
        $order = $this->order($card);
        $service = app(OrderUpdateService::class);
        $service->update($order->fresh(), ['status' => 'cancelled']);
        $card->fresh()->deduct(9000);

        $this->assertSame(OrderUpdateService::GIFT_CARD_SPENT_MESSAGE, $service->compositionLockedReason($order->fresh(), ['status' => 'new']));
        $this->assertFalse($service->update($order->fresh(), ['status' => 'new']));
        $this->assertSame(OrderStatus::CANCELLED, $order->fresh()->status);
        $this->assertEquals(1000, $card->fresh()->balance);
    }

    public function test_a_late_payment_of_a_cancelled_order_takes_the_certificate_again(): void
    {
        $card = $this->card();
        $order = $this->order($card);
        app(OrderCreationService::class)->cancelOrder($order);

        $order->fresh()->updatePaymentStatus(PaymentStatus::PAID, 'tx-'.uniqid());

        $this->assertEquals(0, $card->fresh()->balance);
    }

    public function test_order_card_splits_the_client_turnover(): void
    {
        $order = $this->order($this->card());
        $client = Client::findOrFail($order->client_id);
        $this->order($cancelled = $this->card(3000));
        app(OrderCreationService::class)->cancelOrder(Order::where('gift_card_id', $cancelled->id)->firstOrFail());

        $controller = app(\App\Http\Controllers\Api\Admin\OrderViewController::class);
        $stats = $controller->show(request(), $order->fresh())->getData(true)['client_stats'];

        $this->assertEquals((float) $client->orders()->sum('total_amount'), $stats['orders_total']);
        $this->assertEquals(10000, $stats['gift_card_total']);
    }

    public function test_a_fully_covered_order_is_paid_at_once_and_survives_auto_cancel(): void
    {
        $card = $this->card(15000);
        $notified = [];
        $this->partialMock(\App\Services\Notifications\OrderNotificationService::class, function ($mock) use (&$notified) {
            $mock->shouldReceive('notifyOrderCreated')->andReturnUsing(function ($order) use (&$notified) {
                $notified[] = 'created:'.($order->isPaid() ? 'paid' : 'unpaid');
            });
            $mock->shouldReceive('notifyOrderPaid')->andReturnUsing(function ($order) use (&$notified, $mock) {
                $notified[] = 'paid:'.($mock->shouldNotifyPaid($order) ? 'sent' : 'skipped');
            });
        });
        $order = $this->order($card);

        $this->assertEquals([0, 10120], [$order->total_amount, $order->gift_card_amount]);
        $this->assertSame(PaymentStatus::PAID, $order->payment_status);
        $this->assertNotNull($order->paid_at);
        $this->assertEquals(4880, $card->fresh()->balance);
        $this->assertSame(['created:paid', 'paid:sent'], $notified);
        $this->assertFalse($order->canAcceptPayment());

        $order->forceFill(['reservation_expires_at' => now()->subHour(), 'created_at' => now()->subDay()])->save();
        $this->artisan('orders:cancel-unpaid')->assertSuccessful();
        $this->assertSame(OrderStatus::NEW, $order->fresh()->status);

        $message = app(OrderMessageBuilder::class)->buildOrderPaid($order->fresh())['message'];
        $this->assertStringContainsString('Сертификатом: 10 120 ₽.', $message);
        $this->assertStringNotContainsString('доплата', $message);

        $this->assertTrue(app(OrderCreationService::class)->cancelOrder($order->fresh()));
        $this->assertEquals(15000, $card->fresh()->balance);
    }

    public function test_an_item_added_to_a_covered_order_becomes_a_debt(): void
    {
        $order = $this->order($this->card(10120));
        $balance = app(\App\Services\Order\OrderPaymentBalance::class);
        $this->assertSame('settled', $balance->forOrder($order)['state']);

        $order->update(['delivery_cost' => 300]);
        $order->updateTotalAmount();

        $this->assertEquals(300, $balance->amountDue($order->fresh()));
    }

    public function test_an_unpaid_order_that_became_covered_is_paid_instead_of_cancelled(): void
    {
        $order = $this->order($this->card());
        $order->items()->first()->update(['price' => 5000]);
        $order->updateTotalAmount();
        $order->forceFill(['reservation_expires_at' => now()->subMinute()])->save();
        $this->assertEquals(0, $order->total_amount);

        $this->artisan('orders:cancel-unpaid')->assertSuccessful();

        $this->assertSame([OrderStatus::NEW, PaymentStatus::PAID], [$order->fresh()->status, $order->fresh()->payment_status]);
    }

    public function test_an_order_with_a_rest_to_pay_is_still_cancelled_by_timeout(): void
    {
        $order = $this->order($card = $this->card());
        $order->forceFill(['reservation_expires_at' => now()->subMinute()])->save();

        $this->artisan('orders:cancel-unpaid')->assertSuccessful();

        $this->assertSame(OrderStatus::CANCELLED, $order->fresh()->status);
        $this->assertEquals(10000, $card->fresh()->balance);
    }

    public function test_a_copy_of_the_order_costs_the_full_price(): void
    {
        foreach ([15000, 10000] as $nominal) {
            $order = $this->order($card = $this->card($nominal));
            $left = $card->fresh()->balance;

            $id = app(\App\Http\Controllers\Api\Admin\OrderController::class)->duplicate($order->fresh())->getData(true)['order']['id'];
            $copy = Order::findOrFail($id);

            $this->assertFalse($copy->hasGiftCard());
            $this->assertEquals(10120, $copy->total_amount);

            $copy->forceFill(['reservation_expires_at' => now()->subMinute()])->save();
            $this->artisan('orders:cancel-unpaid')->assertSuccessful();
            $this->assertSame(PaymentStatus::PENDING, $copy->fresh()->payment_status);
            $this->assertEquals($left, $card->fresh()->balance);
        }
    }

    public function test_an_order_without_money_taken_from_the_card_is_not_settled(): void
    {
        $order = $this->order($card = $this->card());
        $order->items()->first()->update(['price' => 5000]);
        $order->updateTotalAmount();
        \App\Models\GiftCard\GiftCardTransaction::query()->where('order_id', $order->id)->delete();

        $this->assertFalse($order->fresh()->settleByGiftCard());
        $this->assertSame(PaymentStatus::PENDING, $order->fresh()->payment_status);
    }
}
