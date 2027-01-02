<?php

namespace Tests\Feature\Order;

use App\Enums\PaymentStatus;
use App\Jobs\GiftCard\SendGiftCardJob;
use App\Models\Client;
use App\Models\GiftCard\GiftCard;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PromoCode;
use App\Models\Promotion;
use App\Models\UserProfile;
use App\Services\GiftCard\GiftCardService;
use App\Services\Notifications\Channels\TelegramNotificationChannel;
use App\Services\Notifications\Jobs\SendNotificationJob;
use App\Services\Payment\RobokassaService;
use App\Services\Payment\YandexPayService;
use App\Services\Promotion\PromotionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Покупка подарочного сертификата: в чеке он проходит как аванс, скидки и акции на него не действуют,
 * после оплаты покупатель получает сертификат на почту и в привязанные мессенджеры.
 */
class GiftCertificatePurchaseTest extends TestCase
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

    /** @return array{0: Product, 1: ProductVariant} */
    private function certificate(float $nominal = 2000): array
    {
        $product = Product::create([
            'name' => PromoCode::GIFT_CARD_PRODUCT_NAME, 'price' => $nominal, 'currency' => 'RUB', 'vat' => 5,
            'is_active' => true, 'has_variants' => true, 'stock_quantity' => 100,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id, 'name' => 'Номинал '.$nominal, 'sku' => 'gc-'.uniqid(),
            'price' => $nominal, 'additional_cost' => 0, 'stock_quantity' => 100,
        ]);

        return [$product, $variant];
    }

    private function goods(float $price = 1500): Product
    {
        return Product::create([
            'name' => 'Обычный товар '.uniqid(), 'price' => $price, 'currency' => 'RUB', 'vat' => 5,
            'is_active' => true, 'has_variants' => false, 'stock_quantity' => 100,
        ]);
    }

    /** Заказ: сертификат 2 000 ₽, обычный товар 1 500 ₽ и доставка 300 ₽. */
    private function mixedOrder(string $paymentMethod): Order
    {
        [$product, $variant] = $this->certificate();
        $order = Order::factory()->create([
            'payment_method' => $paymentMethod, 'payment_status' => PaymentStatus::PENDING, 'status' => 'new',
            'total_amount' => 3800, 'delivery_cost' => 300, 'view_token' => bin2hex(random_bytes(16)),
            'email' => 'buyer@example.com', 'created_at' => now(), 'moysklad_order_uuid' => null,
        ]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'product_variant_id' => $variant->id, 'quantity' => 1, 'price' => 2000, 'discount' => 0]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $this->goods()->id, 'quantity' => 1, 'price' => 1500, 'discount' => 0]);

        return $order->fresh();
    }

    public function test_cloudpayments_receipt_marks_only_the_certificate_as_an_advance_payment(): void
    {
        $order = $this->mixedOrder('card_ru');

        $receipt = $this->postJson("/api/public/orders/{$order->view_token}/cloudpayments/intent")->assertOk()->json('payment.receipt');

        $this->assertSame(3, $receipt['items'][0]['method']);
        $this->assertSame(10, $receipt['items'][0]['object']);
        $this->assertArrayNotHasKey('method', $receipt['items'][1]);
        $this->assertArrayNotHasKey('object', $receipt['items'][1]);
        $this->assertSame('Доставка', $receipt['items'][2]['label']);
        $this->assertArrayNotHasKey('method', $receipt['items'][2]);
        $this->assertEquals(['electronic' => 3800], $receipt['amounts']);
        $this->assertSame('buyer@example.com', $receipt['email']);
    }

    public function test_robokassa_receipt_marks_only_the_certificate_as_an_advance_payment(): void
    {
        $receipt = app(RobokassaService::class)->buildReceipt($this->mixedOrder('robokassa'), 3800);

        $this->assertSame(['advance', 'payment'], [$receipt['items'][0]['payment_method'], $receipt['items'][0]['payment_object']]);
        $this->assertSame(['full_payment', 'commodity'], [$receipt['items'][1]['payment_method'], $receipt['items'][1]['payment_object']]);
        $this->assertSame(['full_payment', 'service'], [$receipt['items'][2]['payment_method'], $receipt['items'][2]['payment_object']]);
        $this->assertArrayNotHasKey('payments', $receipt);
    }

    public function test_yandex_pay_receipt_marks_only_the_certificate_as_an_advance_payment(): void
    {
        Http::fake(['https://yandex-pay.test/*' => Http::response(['data' => ['paymentUrl' => 'https://sandbox.pay.yandex.ru/pay/x']])]);

        app(YandexPayService::class)->intent($this->mixedOrder('yandex_pay'));

        Http::assertSent(function (Request $request): bool {
            $items = $request->data()['cart']['items'];
            $this->assertSame(['tax' => 8, 'paymentMethodType' => 3, 'paymentSubjectType' => 10], $items[0]['receipt']);
            $this->assertSame(['tax' => 8], $items[1]['receipt']);
            $this->assertSame(['tax' => 8], $items[2]['receipt']);

            return true;
        });
    }

    // ---- скидки и акции

    private function allProductsPromo(string $type = 'percentage', float $amount = 10): PromoCode
    {
        return PromoCode::create([
            'code' => 'ALL'.strtoupper(uniqid()), 'discount_type' => $type, 'discount_amount' => $amount, 'type' => 'all',
            'applies_to_all_products' => true, 'applies_to_all_clients' => true, 'is_active' => true,
            'customer_type' => PromoCode::CUSTOMER_TYPE_ALL, 'discount_behavior' => 'stack',
        ]);
    }

    private function checkout(array $items, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/public/orders', array_merge([
            'user' => ['first_name' => 'Анна', 'last_name' => 'Тестова', 'phone' => '+79990000000', 'email' => 'buyer@example.com'],
            'items' => $items,
            'payment_method' => 'card',
            'privacy_policy_accepted' => true, 'personal_data_consent' => true, 'oferta_accepted' => true,
            'gift_card_data' => [
                'type' => GiftCard::TYPE_ELECTRONIC, 'recipient_type' => 'self', 'sender_name' => 'Анна',
                'delivery_channel' => 'email', 'delivery_type' => 'immediate',
            ],
        ], $extra));
    }

    public function test_a_promo_code_for_all_products_neither_discounts_the_certificate_nor_is_spent(): void
    {
        [$product, $variant] = $this->certificate();

        foreach ([['percentage', 10], ['fixed', 500]] as [$type, $amount]) {
            $promo = $this->allProductsPromo($type, $amount);
            $response = $this->checkout(
                [['product_id' => $product->id, 'product_variant_id' => $variant->id, 'quantity' => 1, 'price' => 2000]],
                ['promo_code' => $promo->code],
            )->assertStatus(201);

            $order = Order::findOrFail($response->json('order.id'));
            $this->assertEquals(2000, $order->total_amount, $type);
            $this->assertEquals(2000, $order->items()->first()->price, $type);
            $this->assertNull($order->promo_code_id);
            $this->assertSame(0, $promo->usages()->count());
        }
    }

    public function test_in_a_mixed_cart_the_promo_code_discounts_only_the_goods(): void
    {
        [$product, $variant] = $this->certificate();
        $goods = $this->goods(1500);

        $response = $this->checkout([
            ['product_id' => $product->id, 'product_variant_id' => $variant->id, 'quantity' => 1, 'price' => 2000],
            ['product_id' => $goods->id, 'quantity' => 1, 'price' => 1350],
        ], [
            'promo_code' => $this->allProductsPromo()->code,
            'delivery_address' => ['country' => 'Россия', 'city' => 'Москва', 'address' => 'Тестовая, 1'],
        ])->assertStatus(201);

        $prices = Order::findOrFail($response->json('order.id'))->items()->pluck('price', 'product_id');
        $this->assertEquals(2000, $prices[$product->id]);
        $this->assertEquals(1350, $prices[$goods->id]);
    }

    public function test_a_fixed_promo_code_goes_to_the_goods_in_full_and_never_to_the_certificate(): void
    {
        [$product, $variant] = $this->certificate();
        $goods = $this->goods(1500);

        $response = $this->checkout([
            ['product_id' => $product->id, 'product_variant_id' => $variant->id, 'quantity' => 1, 'price' => 2000],
            ['product_id' => $goods->id, 'quantity' => 1, 'price' => 1000],
        ], [
            'promo_code' => $this->allProductsPromo('fixed', 500)->code,
            'delivery_address' => ['country' => 'Россия', 'city' => 'Москва', 'address' => 'Тестовая, 1'],
        ])->assertStatus(201);

        $prices = Order::findOrFail($response->json('order.id'))->items()->pluck('price', 'product_id');
        $this->assertEquals(2000, $prices[$product->id]);
        $this->assertEquals(1000, $prices[$goods->id]);
    }

    public function test_the_cart_says_that_the_promo_code_does_not_apply_to_a_certificate(): void
    {
        [$product, $variant] = $this->certificate();
        $goods = $this->goods();
        $promo = $this->allProductsPromo();

        $this->assertFalse($promo->isApplicableToProduct($product->id));
        $this->assertTrue($promo->isApplicableToProduct($goods->id));

        $service = app(\App\Services\PromoCode\PromoCodeService::class);
        $method = new \ReflectionMethod($service, 'isAvailableForProduct');
        $this->assertFalse($method->invoke($service, $promo, $product->id, $variant->id));
        $this->assertTrue($method->invoke($service, $promo, $goods->id, null));
    }

    public function test_certificates_do_not_count_towards_gift_promotions(): void
    {
        Promotion::query()->update(['is_active' => false]);
        $promotion = Promotion::create([
            'type' => Promotion::TYPE_GIFT, 'name' => 'Подарок от 3500', 'min_purchase_amount' => 3500, 'is_active' => true,
            'allow_promo_codes' => true, 'is_stackable' => true, 'priority' => 1, 'times_used' => 0,
        ]);
        [$product, $variant] = $this->certificate(5000);
        $goods = $this->goods(1500);
        $certificate = ['product_id' => $product->id, 'product_variant_id' => $variant->id, 'quantity' => 1, 'price' => 5000];
        $service = app(PromotionService::class);

        $this->assertCount(0, $service->findApplicablePromotions([$certificate], 5000));
        $this->assertCount(0, $service->findApplicablePromotions([$certificate, ['product_id' => $goods->id, 'quantity' => 2, 'price' => 1500]], 8000));
        $this->assertSame([$promotion->id], $service->findApplicablePromotions([$certificate, ['product_id' => $goods->id, 'quantity' => 3, 'price' => 1500]], 9500)->pluck('id')->all());
        $this->assertSame([$promotion->id], $service->findApplicablePromotions([['product_id' => $goods->id, 'quantity' => 3, 'price' => 1500]], 4500)->pluck('id')->all());
    }

    public function test_every_purchased_piece_gets_its_own_certificate(): void
    {
        [$product, $variant] = $this->certificate();

        $response = $this->checkout([['product_id' => $product->id, 'product_variant_id' => $variant->id, 'quantity' => 3, 'price' => 2000]])->assertStatus(201);

        $cards = GiftCard::where('purchase_order_id', $response->json('order.id'))->get();
        $this->assertCount(3, $cards);
        $this->assertCount(3, $cards->pluck('code')->unique());
        $this->assertEquals([2000, 2000, 2000], $cards->pluck('nominal')->map(fn ($n) => (int) $n)->all());
        $this->assertEquals(6000, Order::find($response->json('order.id'))->total_amount);

        // После оплаты включаются и уходят получателю все три.
        Order::find($response->json('order.id'))->updatePaymentStatus(PaymentStatus::PAID, 'tx-'.uniqid());
        $this->assertSame(3, GiftCard::whereKey($cards->pluck('id'))->where('status', GiftCard::STATUS_ACTIVE)->count());
        Bus::assertDispatchedTimes(SendGiftCardJob::class, 3);
    }

    // ---- сообщения после оплаты

    /** @return array<string, array{message: string, data: array}> канал => сообщение «сертификат оформлен» */
    private function issuedMessages(array $card = []): array
    {
        Storage::fake('public');
        Storage::disk('public')->put('gift-certificates/2000.jpg', 'x');
        $client = Client::create(['email' => 'buyer'.uniqid().'@example.com']);
        UserProfile::create(['client_id' => $client->id, 'first_name' => 'Анна', 'telegram_chat_id' => '111', 'max_user_id' => '222', 'vk_user_id' => '333']);
        $order = Order::factory()->create([
            'client_id' => $client->id, 'email' => null, 'status' => 'new', 'payment_status' => 'pending', 'paid_at' => null,
            'total_amount' => 2000, 'created_at' => now(), 'moysklad_order_uuid' => null,
        ]);
        app(GiftCardService::class)->createFromOrder($order->fresh(), array_merge([
            'recipient_type' => 'self', 'delivery_type' => 'immediate', 'delivery_channel' => 'email',
        ], $card), 2000);
        $order->fresh()->updatePaymentStatus(PaymentStatus::PAID, 'tx-'.uniqid());

        $messages = [];
        foreach (Bus::dispatched(SendNotificationJob::class) as $job) {
            $value = fn (string $name) => (new \ReflectionClass($job))->getProperty($name)->getValue($job);
            if (($value('data')['type'] ?? null) === 'gift_card_issued') {
                $messages[$value('channel')] = ['message' => $value('message'), 'data' => $value('data')];
            }
        }

        return $messages;
    }

    public function test_after_payment_messengers_get_the_certificate_with_picture_amount_and_code(): void
    {
        $messages = $this->issuedMessages();
        $code = GiftCard::latest('id')->first()->code;

        $this->assertEqualsCanonicalizing(['email', 'telegram', 'max', 'vk'], array_keys($messages));
        foreach (['telegram', 'max', 'vk'] as $channel) {
            $this->assertStringContainsString('Анна, заботиться о себе — это здорово!', $messages[$channel]['message']);
            $this->assertStringContainsString('Сумма: 2 000 ₽', $messages[$channel]['message']);
            $this->assertStringContainsString('Промокод: '.$code, $messages[$channel]['message']);
            $this->assertStringContainsString('в поле «Подарочная карта»', $messages[$channel]['message']);
        }
        $this->assertStringEndsWith('/storage/gift-certificates/2000.jpg', $messages['telegram']['data']['image_url']);
        $image = [['type' => 'image', 'file_path' => 'gift-certificates/2000.jpg']];
        $this->assertSame($image, $messages['vk']['data']['attachments']);
        $this->assertSame($image, $messages['max']['data']['attachments']);
        // Почта: прежнее короткое подтверждение, сам сертификат уходит отдельным письмом.
        $this->assertStringContainsString('Подарочная карта успешно оформлена!', $messages['email']['message']);
        $this->assertArrayNotHasKey('attachments', $messages['email']['data']);
    }

    public function test_a_certificate_for_someone_else_names_the_recipient_and_escapes_html_for_telegram(): void
    {
        $messages = $this->issuedMessages(['recipient_type' => 'someone', 'recipient_name' => 'Вера <3', 'recipient_email' => 'vera@example.com']);

        $this->assertStringContainsString('Получатель: Вера <3', $messages['vk']['message']);
        $this->assertStringContainsString('Получатель: Вера &lt;3', $messages['telegram']['message']);
        $this->assertStringNotContainsString('заботиться о себе', $messages['vk']['message']);
        // Ограничение Telegram на подпись к картинке.
        $this->assertLessThan(1024, mb_strlen($messages['telegram']['message']));
    }

    public function test_telegram_falls_back_to_text_when_the_picture_is_rejected(): void
    {
        $bot = \DefStudio\Telegraph\Models\TelegraphBot::create(['token' => '1:'.uniqid(), 'name' => 'test']);
        $bot->chats()->create(['chat_id' => '987654321', 'name' => 'chat']);
        $this->mock(\App\Services\Integrations\AmneziaVpnService::class)->shouldReceive('telegramHttp')->andReturnUsing(fn () => Http::asForm());
        Http::fake([
            '*/sendPhoto' => Http::response(['ok' => false, 'description' => 'Bad Request: failed to get HTTP URL content'], 400),
            '*/sendMessage' => Http::response(['ok' => true]),
        ]);
        $channel = app(TelegramNotificationChannel::class);

        $this->assertTrue($channel->send('987654321', 'Текст', ['image_url' => 'https://x.test/1.jpg', 'image_optional' => true]));
        $this->assertFalse($channel->send('987654321', 'Текст', ['image_url' => 'https://x.test/1.jpg']));
        Http::assertSentCount(3);
    }
}
