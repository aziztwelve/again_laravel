<?php

namespace Tests\Feature\Order;

use App\Models\Client;
use App\Models\MailSetting;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Скидка в письме «Заказ №…» и в данных для печати чека: один раз, и суммы сходятся с итогом. */
class OrderReceiptEmailTest extends TestCase
{
    use DatabaseTransactions;

    private function order(): Order
    {
        Queue::fake();
        $product = Product::create([
            'name' => 'Receipt test', 'slug' => 'receipt-test-'.uniqid(), 'price' => 3490,
            'currency' => 'RUB', 'is_active' => true, 'has_variants' => false, 'stock_quantity' => 10,
        ]);
        $order = Order::create([
            'order_number' => 'RE-'.uniqid(), 'status' => 'new', 'payment_status' => 'pending',
            'client_id' => Client::factory()->create(['email' => 'receipt-'.uniqid().'@example.test'])->id, 'total_amount' => 2216.10, 'delivery_cost' => 0,
            'discount_amount' => 1273.90, 'total_items_discount' => 1000, 'total_promo_discount' => 273.90,
        ]);
        $order->items()->create(['product_id' => $product->id, 'quantity' => 1, 'price' => 2216.10, 'discount' => 1273.90]);

        return $order;
    }

    public function test_letter_shows_full_price_and_discount_once(): void
    {
        $order = $this->order();
        // Письмо остаётся в памяти: почтовый драйвер array.
        MailSetting::query()->delete();
        (new MailSetting)->forceFill([
            'mailer' => 'array', 'host' => 'localhost', 'port' => 25, 'username' => 'x', 'password' => 'x',
            'encryption' => 'tls', 'from_address' => 'shop@example.test',
        ])->save();
        Sanctum::actingAs(User::factory()->create());

        $this->postJson("/api/orders/{$order->id}/send-email")->assertOk();

        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $text = preg_replace('/\s+/u', ' ', strip_tags($messages[0]->getOriginalMessage()->getHtmlBody()));
        $this->assertStringContainsString('Сумма: 3 490 ₽', $text);
        $this->assertStringContainsString('−1 274 ₽', $text);
        $this->assertStringNotContainsString('2 548', $text);
        $this->assertStringContainsString('Итого к оплате: 2 216 ₽', $text);
    }

    public function test_print_data_has_full_price_and_discount_once(): void
    {
        $order = $this->order();
        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/orders/{$order->id}/view")->assertOk()
            ->assertJsonPath('receipt.discount', 1273.9)
            ->assertJsonPath('receipt.prices.'.$order->items()->value('id'), 3490);
    }
}
