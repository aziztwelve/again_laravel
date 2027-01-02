<?php

namespace Tests\Feature\Cart;

use App\Models\Cart;
use App\Models\CartCommunication;
use App\Models\Client;
use App\Models\Image;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\UserProfile;
use App\Services\Cart\AbandonedCartService;
use App\Services\Notifications\Jobs\SendNotificationJob;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AbandonedCartTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['abandoned_cart.enabled' => true]);
        \App\Models\Setting::where('key', 'abandoned_cart_settings')->delete();

        // Заглушка mail_settings — без неё падает резолв ConversationService.
        \App\Models\MailSetting::create([
            'mailer' => 'smtp',
            'host' => 'localhost',
            'port' => 25,
            'username' => 'test',
            'password' => 'secret',
            'from_address' => 'test@example.com',
        ]);

    }

    private function service(): AbandonedCartService
    {
        return app(AbandonedCartService::class);
    }

    private function client(array $profile = ['email_only' => true]): Client
    {
        static $i = 0;
        $i++;

        $client = Client::create([
            'email' => $profile['email'] ?? "cart{$i}@example.com",
            'password' => bcrypt('secret'),
        ]);

        UserProfile::create([
            'client_id' => $client->id,
            'first_name' => 'Тест',
            'last_name' => 'Клиент',
            'phone' => $profile['phone'] ?? null,
            'telegram_chat_id' => $profile['telegram_chat_id'] ?? null,
            'max_user_id' => $profile['max_user_id'] ?? null,
            'vk_user_id' => $profile['vk_user_id'] ?? null,
        ]);

        return $client->fresh('profile');
    }

    private function product(): Product
    {
        static $i = 0;
        $i++;

        return Product::create([
            'name' => "Товар {$i}",
            'slug' => "tovar-{$i}-".uniqid(),
            'price' => 1990,
            'currency' => 'RUB',
            'is_active' => true,
            'has_variants' => false,
            'stock_quantity' => 10,
        ]);
    }

    private function cart(Client $client, ?string $status, \DateTimeInterface $activity, array $extra = []): Cart
    {
        $cart = Cart::create(array_merge([
            'client_id' => $client->id,
            'status' => $status,
            'created_at' => $activity,
            'updated_at' => $activity,
            'total' => 1990,
            'total_original' => 1990,
            'total_discount' => 0,
        ], $extra));

        $cart->items()->create([
            'product_id' => $this->product()->id,
            'quantity' => 1,
            'price' => 1990,
            'price_original' => 1990,
            'total' => 1990,
            'total_original' => 1990,
            'total_discount' => 0,
        ]);

        return $cart->fresh('items');
    }

    public function test_starts_chain_after_thirty_minutes_but_keeps_cart_active(): void
    {
        $stale = $this->cart($this->client(), 'active', now()->subMinutes(31));
        $fresh = $this->cart($this->client(), 'active', now()->subMinutes(29));

        $marked = $this->service()->markAbandonedCarts();

        $this->assertSame(1, $marked);
        $stale->refresh();
        $this->assertSame('active', $stale->status);
        $this->assertNotNull($stale->abandoned_at);
        $this->assertNotNull($stale->recovery_token);

        $fresh->refresh();
        $this->assertSame('active', $fresh->status);
    }

    public function test_sends_first_step_and_is_idempotent(): void
    {
        Queue::fake();

        $client = $this->client(['email' => 'buyer@example.com']);
        $cart = $this->cart($client, 'abandoned', now()->subMinutes(91), [
            'abandoned_at' => now()->subMinutes(91),
            'recovery_token' => 'tok'.uniqid(),
        ]);

        $result = $this->service()->processChain();

        $this->assertSame(1, $result['sent']);
        Queue::assertPushed(SendNotificationJob::class, 1);

        $this->assertDatabaseHas('cart_communications', [
            'cart_id' => $cart->id,
            'step' => 1,
            'channel' => 'email',
            'status' => 'queued',
        ]);

        // Повторный прогон не должен слать шаг 1 ещё раз.
        $result2 = $this->service()->processChain();
        $this->assertSame(0, $result2['sent']);
        Queue::assertPushed(SendNotificationJob::class, 1);
        $this->assertSame(1, CartCommunication::where('cart_id', $cart->id)->count());
    }

    public function test_first_step_is_sent_after_two_hours_from_activity_while_cart_is_active(): void
    {
        Queue::fake();

        $cart = $this->cart($this->client(['email' => 'active@example.com']), 'active', now()->subMinutes(31));
        $this->assertSame(1, $this->service()->markAbandonedCarts());

        // Детект уже состоялся, а первое касание наступает ещё через 90 минут.
        $cart->update(['abandoned_at' => now()->subMinutes(91)]);
        $result = $this->service()->processChain();

        $this->assertSame(1, $result['sent']);
        $cart->refresh();
        $this->assertSame('active', $cart->status);
        $this->assertDatabaseHas('cart_communications', [
            'cart_id' => $cart->id,
            'step' => 1,
            'channel' => 'email',
        ]);
    }

    public function test_new_activity_restarts_the_recovery_chain_with_a_new_cycle(): void
    {
        Queue::fake();

        $cart = $this->cart($this->client(['email' => 'restart@example.com']), 'active', now()->subMinutes(31));
        $this->service()->markAbandonedCarts();
        $cart->refresh();
        $firstCycle = $cart->recovery_cycle;

        $cart->update(['abandoned_at' => now()->subMinutes(91)]);
        $this->service()->processChain();
        $this->assertSame(1, CartCommunication::where('cart_id', $cart->id)->count());

        $cart->update(['last_activity_at' => now()]);
        $cart->refresh();
        $this->assertNull($cart->abandoned_at);

        $cart->update(['last_activity_at' => now()->subMinutes(31)]);
        $this->service()->markAbandonedCarts();
        $cart->refresh();
        $this->assertSame($firstCycle + 1, $cart->recovery_cycle);

        $cart->update(['abandoned_at' => now()->subMinutes(91)]);
        $result = $this->service()->processChain();

        $this->assertSame(1, $result['sent']);
        $this->assertSame(2, CartCommunication::where('cart_id', $cart->id)->count());
    }

    public function test_cart_change_cancels_started_chain_until_it_is_inactive_for_thirty_minutes_again(): void
    {
        Queue::fake();

        $cart = $this->cart($this->client(['email' => 'changed@example.com']), 'active', now()->subMinutes(31));
        $this->assertSame(1, $this->service()->markAbandonedCarts());
        $cart->refresh();

        // The cart was changed before the first reminder becomes due.
        $cart->update(['last_activity_at' => now()]);
        $cart->refresh();

        $this->assertNull($cart->abandoned_at);
        $this->assertSame(0, $this->service()->processChain()['sent']);
        Queue::assertNothingPushed();

        $cart->update(['last_activity_at' => now()->subMinutes(29)]);
        $this->assertSame(0, $this->service()->markAbandonedCarts());

        $cart->update(['last_activity_at' => now()->subMinutes(31)]);
        $this->assertSame(1, $this->service()->markAbandonedCarts());
    }

    public function test_cart_becomes_abandoned_only_after_third_step_is_queued(): void
    {
        Queue::fake();

        $cart = $this->cart($this->client(['email' => 'third@example.com']), 'active', now()->subHours(48), [
            'abandoned_at' => now()->subHours(48),
            'recovery_token' => 'third-'.uniqid(),
        ]);

        $result = $this->service()->processChain();

        $this->assertSame(3, $result['sent']);
        Queue::assertPushed(SendNotificationJob::class, 3);
        $cart->refresh();
        $this->assertSame('abandoned', $cart->status);
        $this->assertSame(3, CartCommunication::where('cart_id', $cart->id)->count());
    }

    public function test_identical_browser_sync_does_not_restart_a_running_chain(): void
    {
        Queue::fake();
        $client = $this->client();
        $cart = $this->cart($client, 'active', now()->subHours(3), [
            'last_activity_at' => now()->subHours(3),
            'abandoned_at' => now()->subHours(2), 'recovery_cycle' => 4,
            'recovery_token' => 'unchanged-token',
        ]);
        $activity = $cart->last_activity_at->toDateTimeString();
        $started = $cart->abandoned_at->toDateTimeString();
        $item = $cart->items->first();
        $this->actingAs($client, 'sanctum');
        $payload = ['items' => [['product_id' => $item->product_id, 'qty' => 1, 'price' => 1990]]];
        $this->postJson('/api/cart/items/bulk', $payload)->assertOk();
        $this->postJson('/api/cart/items/bulk', $payload)->assertOk();
        $cart->refresh();
        $this->assertSame($activity, $cart->last_activity_at->toDateTimeString());
        $this->assertSame($started, $cart->abandoned_at->toDateTimeString());
        $this->assertSame('unchanged-token', $cart->recovery_token);
        $this->assertSame(4, $cart->recovery_cycle);
        Queue::assertNothingPushed();
    }

    public function test_sync_after_an_order_does_not_resurrect_an_older_abandoned_cart(): void
    {
        Queue::fake();
        $client = $this->client();
        $old = $this->cart($client, 'abandoned', now()->subDays(5));
        $this->cart($client, 'ordered', now()->subDay());
        $this->actingAs($client, 'sanctum');
        $this->postJson('/api/cart/items/bulk', ['items' => [[
            'product_id' => $old->items->first()->product_id, 'qty' => 1, 'price' => 1990,
        ]]])->assertOk();
        $this->assertSame('abandoned', $old->fresh()->status);
        $this->assertSame(3, Cart::where('client_id', $client->id)->count());
        $this->assertNotSame($old->id, Cart::where('client_id', $client->id)->where('status', 'active')->firstOrFail()->id);
        Queue::assertNothingPushed();
    }

    public function test_completed_chain_stays_stopped_on_reload_and_new_channels_but_restarts_for_changed_items(): void
    {
        Queue::fake();
        $client = $this->client();
        $cart = $this->cart($client, 'active', now()->subHours(49), [
            'last_activity_at' => now()->subHours(49),
            'abandoned_at' => now()->subHours(48), 'recovery_cycle' => 1,
        ]);
        $this->assertSame(3, $this->service()->processChain()['sent']);
        $item = $cart->items->first();
        $this->actingAs($client, 'sanctum');
        $payload = ['items' => [['product_id' => $item->product_id, 'qty' => 1, 'price' => 1990]]];
        $this->postJson('/api/cart/items/bulk', $payload)->assertOk();
        $this->postJson('/api/cart/items/bulk', $payload)->assertOk();
        $this->assertSame(1, Cart::where('client_id', $client->id)->count());
        $this->assertSame('abandoned', $cart->fresh()->status);
        $this->assertSame(1, $cart->fresh()->recovery_cycle);
        // A contact added after step three must not receive the old chain.
        $client->profile->update(['telegram_chat_id' => '123456789']);
        $this->travel(7)->days();
        $this->assertSame(0, $this->service()->markAbandonedCarts());
        $this->assertSame(0, $this->service()->processChain()['sent']);
        $this->assertSame(0, $this->service()->processChain()['sent']);
        Queue::assertPushed(SendNotificationJob::class, 3);
        $this->assertSame(3, $cart->communications()->count());
        // A real quantity change is a new shopping attempt on the same cart.
        $payload['items'][0]['qty'] = 2;
        $this->postJson('/api/cart/items/bulk', $payload)->assertOk();
        $this->assertSame('active', $cart->fresh()->status);
        $this->assertNull($cart->fresh()->abandoned_at);
        $this->travel(31)->minutes();
        $this->assertSame(1, $this->service()->markAbandonedCarts());
        $this->assertSame(2, $cart->fresh()->recovery_cycle);
        $this->assertSame(1, Cart::where('client_id', $client->id)->count());
    }

    public function test_new_client_receives_first_order_copy(): void
    {
        $client = $this->client(['email' => 'new@example.com']);
        $cart = $this->cart($client, 'abandoned', now(), ['recovery_token' => 'new-'.uniqid()]);

        $message = $this->service()->buildMessage($cart->fresh('client.profile', 'items.product'), 2);

        $this->assertSame('Дарим 10% на первый заказ 🤍', $message['subject']);
        $this->assertStringContainsString('FIRST10', $message['body']);
    }

    public function test_returning_client_receives_returning_copy(): void
    {
        $client = $this->client(['email' => 'returning@example.com']);
        Order::create([
            'order_number' => 'TEST-'.uniqid(),
            'client_id' => $client->id,
            'status' => 'delivered',
            'payment_status' => 'paid',
            'total_amount' => 1990,
        ]);
        $cart = $this->cart($client, 'abandoned', now(), ['recovery_token' => 'returning-'.uniqid()]);

        $message = $this->service()->buildMessage($cart->fresh('client.profile', 'items.product'), 1);

        $this->assertSame('Тест, вы снова выбрали нас ❤️', $message['subject']);
        $this->assertStringContainsString('приоритетная обработка', $message['body']);
        $this->assertStringNotContainsString('FIRST10', $message['body']);
    }

    public function test_email_uses_product_name_and_absolute_image_url_for_variant(): void
    {
        config(['app.url' => 'https://againdev3.ru']);

        $cart = $this->cart($this->client(), 'abandoned', now(), ['recovery_token' => 'variant-'.uniqid()]);
        $product = $cart->items()->firstOrFail()->product;
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => '100 мл',
            'sku' => 'variant-'.uniqid(),
            'price' => 1990,
        ]);
        $variant->images()->save(new Image([
            'path' => 'products/test-product.jpg',
            'url' => '/storage/products/test-product.jpg',
            'order' => 1,
            'is_main' => true,
        ]));
        $cart->items()->update(['product_variant_id' => $variant->id]);

        $message = $this->service()->buildMessage(
            $cart->fresh(['client.profile', 'items.product', 'items.productVariant.images', 'items.color']),
            1
        );
        $html = preg_replace('/\s+/', ' ', $message['html']);

        $this->assertStringContainsString('<strong>'.$product->name.'</strong>', $html);
        $this->assertStringContainsString('100 мл · 1 шт.', $html);
        $this->assertStringContainsString('src="https://againdev3.ru/api/product/image/lg_test-product.jpg"', $html);
        $this->assertStringNotContainsString('<strong>100 мл</strong>', $html);
        $this->assertStringContainsString($product->name.' (100 мл)', $message['body']);
    }

    public function test_sends_abandoned_cart_to_every_available_channel(): void
    {
        Queue::fake();

        $client = $this->client([
            'email' => 'all@example.com',
            'telegram_chat_id' => '123456',
            'max_user_id' => '234567',
            'vk_user_id' => '345678',
        ]);
        $cart = $this->cart($client, 'abandoned', now()->subMinutes(91), [
            'abandoned_at' => now()->subMinutes(91),
            'recovery_token' => 'tok'.uniqid(),
        ]);

        $result = $this->service()->processChain();

        $this->assertSame(4, $result['sent']);
        Queue::assertPushed(SendNotificationJob::class, 4);
        $this->assertSame(4, CartCommunication::where('cart_id', $cart->id)->where('step', 1)->count());
    }

    public function test_resolves_all_available_transactional_channels(): void
    {
        $client = $this->client([
            'email' => 'x@example.com',
            'telegram_chat_id' => '123456',
            'max_user_id' => '234567',
            'vk_user_id' => '345678',
        ]);

        $cart = $this->cart($client, 'abandoned', now());

        $recipients = $this->service()->resolveChannels($cart);

        $this->assertSame(['email', 'telegram', 'max', 'vk'], array_column($recipients, 'channel'));
        $this->assertSame(['x@example.com', '123456', '234567', '345678'], array_column($recipients, 'recipient_id'));
    }

    public function test_step_is_skipped_when_no_transactional_contact(): void
    {
        Queue::fake();

        // Клиент без контактов: email null, профиль пустой.
        $client = Client::create(['email' => null, 'password' => bcrypt('x')]);
        UserProfile::create(['client_id' => $client->id, 'first_name' => 'N']);

        $cart = $this->cart($client->fresh('profile'), 'abandoned', now()->subMinutes(91), [
            'abandoned_at' => now()->subMinutes(91),
            'recovery_token' => 'tok'.uniqid(),
        ]);

        $result = $this->service()->processChain();

        $this->assertSame(0, $result['sent']);
        $this->assertSame(1, $result['skipped']);
        Queue::assertNothingPushed();
        $this->assertDatabaseMissing('cart_communications', [
            'cart_id' => $cart->id,
            'step' => 1,
        ]);
    }

    public function test_restore_endpoint_returns_items(): void
    {
        $cart = $this->cart($this->client(), 'abandoned', now()->subHour(), [
            'abandoned_at' => now()->subHour(),
            'recovery_token' => 'restore-token-123',
        ]);

        $response = $this->getJson('/api/public/cart/restore/restore-token-123');

        $response->assertOk()
            ->assertJson(['success' => true, 'cart_id' => $cart->id])
            ->assertJsonStructure(['items' => [['product_id', 'qty', 'name', 'price']]]);
    }

    public function test_restore_link_can_be_opened_more_than_once(): void
    {
        $cart = $this->cart($this->client(), 'abandoned', now()->subHour(), [
            'abandoned_at' => now()->subHour(),
            'recovery_token' => 'reusable-restore-token',
        ]);

        $this->getJson('/api/public/cart/recovery/reusable-restore-token')
            ->assertOk()
            ->assertJson(['success' => true, 'cart_id' => $cart->id]);

        $cart->refresh();
        $this->assertSame('reusable-restore-token', $cart->recovery_token);
        $this->assertSame('active', $cart->status);

        $this->getJson('/api/public/cart/recovery/reusable-restore-token')
            ->assertOk()
            ->assertJson(['success' => true, 'cart_id' => $cart->id]);
    }

    public function test_restore_variant_uses_parent_product_name_and_image(): void
    {
        $cart = $this->cart($this->client(), 'abandoned', now()->subHour(), [
            'abandoned_at' => now()->subHour(),
            'recovery_token' => 'restore-variant-123',
        ]);
        $product = $cart->items()->firstOrFail()->product;
        $product->images()->save(new Image([
            'path' => 'products/parent-product.webp',
            'url' => '/storage/products/parent-product.webp',
            'order' => 1,
            'is_main' => true,
        ]));
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Размер M',
            'sku' => 'restore-variant-m',
            'price' => 1990,
            'is_active' => true,
        ]);
        $cart->items()->update(['product_variant_id' => $variant->id]);

        $this->getJson('/api/public/cart/recovery/restore-variant-123')
            ->assertOk()
            ->assertJsonPath('items.0.name', $product->name)
            ->assertJsonPath('items.0.slug', $product->slug)
            ->assertJsonPath('items.0.main_image.path', 'products/parent-product.webp')
            ->assertJsonPath('items.0.selected_variant.id', $variant->id)
            ->assertJsonPath('items.0.selected_variant.name', 'Размер M');
    }

    public function test_restore_endpoint_404_for_unknown_token(): void
    {
        $this->getJson('/api/public/cart/restore/nope')->assertStatus(404);
    }

    // ===================== Гости не участвуют в abandoned-cart =====================

    /**
     * Гостевая корзина (без client_id) с непустым составом.
     */
    private function guestCart(?string $status, \DateTimeInterface $activity, array $extra = []): Cart
    {
        $cart = Cart::create(array_merge([
            'guest_token' => 'guest-'.uniqid(),
            'status' => $status,
            'created_at' => $activity,
            'updated_at' => $activity,
            'last_activity_at' => $activity,
            'total' => 1990,
            'total_original' => 1990,
            'total_discount' => 0,
        ], $extra));

        $cart->items()->create([
            'product_id' => $this->product()->id,
            'quantity' => 1,
            'price' => 1990,
            'price_original' => 1990,
            'total' => 1990,
            'total_original' => 1990,
            'total_discount' => 0,
        ]);

        return $cart->fresh('items');
    }

    public function test_does_not_mark_guest_cart_as_abandoned(): void
    {
        $cart = $this->guestCart('active', now()->subHours(25));

        $marked = $this->service()->markAbandonedCarts();

        $this->assertSame(0, $marked);
        $cart->refresh();
        $this->assertSame('active', $cart->status);
        $this->assertNull($cart->abandoned_at);
        $this->assertNull($cart->recovery_token);
    }

    public function test_guest_with_consent_does_not_resolve_channel(): void
    {
        $cart = $this->guestCart('abandoned', now(), [
            'email' => 'guest@example.com',
            'marketing_consent' => true,
            'consent_at' => now(),
        ]);

        [$channel, $recipient] = $this->service()->resolveChannel($cart);

        $this->assertNull($channel);
        $this->assertNull($recipient);
    }

    public function test_guest_with_consent_is_not_in_chain(): void
    {
        Queue::fake();

        $cart = $this->guestCart('abandoned', now()->subHour(), [
            'abandoned_at' => now()->subHour(),
            'recovery_token' => 'g-tok-'.uniqid(),
            'email' => 'guest@example.com',
            'marketing_consent' => true,
            'consent_at' => now(),
        ]);

        $result = $this->service()->processChain();

        $this->assertSame(0, $result['sent']);
        $this->assertSame(0, $result['skipped']);
        Queue::assertNothingPushed();
        $this->assertDatabaseMissing('cart_communications', ['cart_id' => $cart->id]);
    }

    public function test_guest_recovery_token_is_not_accepted(): void
    {
        $cart = $this->guestCart('abandoned', now()->subHour(), [
            'abandoned_at' => now()->subHour(),
            'recovery_token' => 'recover-me-1',
        ]);

        $this->getJson('/api/public/cart/recovery/recover-me-1')
            ->assertStatus(404);

        $cart->refresh();
        $this->assertSame('abandoned', $cart->status);
    }

    public function test_update_contact_endpoint_saves_consent(): void
    {
        $response = $this->patchJson('/api/cart/contact', [
            'email' => 'guest@example.com',
            'phone' => '+79990001122',
            'consent' => true,
        ]);

        $response->assertOk()->assertJson(['success' => true]);

        $this->assertDatabaseHas('cart', [
            'email' => 'guest@example.com',
            'phone' => '+79990001122',
            'marketing_consent' => 1,
        ]);
    }

    public function test_guest_order_links_cart_by_guest_token(): void
    {
        $cart = $this->guestCart('active', now(), ['guest_token' => 'order-guest-tok']);

        $order = app(\App\Services\Order\OrderCreationService::class)->createOrder([
            'total' => 1990,
            'guest_token' => 'order-guest-tok',
        ], null);

        $cart->refresh();
        $this->assertSame('ordered', $cart->status);
        $this->assertNotNull($cart->ordered_at);
        $this->assertSame($cart->id, $order->cart_id);
    }

    // ===================== Ручная отправка (F) + версии (G) — Фаза 4 =====================

    public function test_send_manual_reminder_sends_and_logs(): void
    {
        Queue::fake();

        $client = $this->client(['email' => 'manual@example.com']);
        $cart = $this->cart($client, 'abandoned', now());

        $result = $this->service()->sendManual($cart);

        $this->assertTrue($result['ok']);
        Queue::assertPushed(SendNotificationJob::class, 1);
        $this->assertDatabaseHas('cart_communications', [
            'cart_id' => $cart->id,
            'type' => 'manual',
            'status' => 'queued',
            'step' => null,
        ]);
    }

    public function test_send_manual_generates_recovery_token_and_link(): void
    {
        Queue::fake();

        $client = $this->client(['email' => 'link@example.com']);
        // active-корзина без recovery_token — как при ручной отправке из админки.
        $cart = $this->cart($client, 'active', now());
        $this->assertNull($cart->recovery_token);

        $result = $this->service()->sendManual($cart);
        $this->assertTrue($result['ok']);

        // Токен выдан лениво и сохранён.
        $cart->refresh();
        $this->assertNotNull($cart->recovery_token);

        // Ссылка в письме содержит токен и не оканчивается на «/recovery/» (404).
        $base = rtrim((string) config('abandoned_cart.recovery_url'), '/');
        $body = $this->service()->buildMessage($cart, 1)['body'];
        $this->assertStringContainsString($base.'/'.$cart->recovery_token, $body);
        $this->assertStringNotContainsString($base."/\n", $body);
        $this->assertStringNotContainsString($base.'/ ', $body);
    }

    public function test_send_manual_is_throttled(): void
    {
        Queue::fake();

        $client = $this->client(['email' => 'm2@example.com']);
        $cart = $this->cart($client, 'abandoned', now());

        $first = $this->service()->sendManual($cart);
        $this->assertTrue($first['ok']);

        $second = $this->service()->sendManual($cart);
        $this->assertFalse($second['ok']);
        $this->assertSame('throttled', $second['reason']);

        Queue::assertPushed(SendNotificationJob::class, 1);
    }

    public function test_send_manual_blocked_for_guest(): void
    {
        $cart = $this->guestCart('abandoned', now(), [
            'email' => 'guest@example.com',
            'marketing_consent' => true,
        ]);

        $result = $this->service()->sendManual($cart);

        $this->assertFalse($result['ok']);
        $this->assertSame('not_eligible', $result['reason']);
    }

    public function test_remind_endpoint_sends(): void
    {
        Queue::fake();

        $client = $this->client(['email' => 'ep@example.com']);
        $cart = $this->cart($client, 'abandoned', now());

        $this->actingAs(\App\Models\User::factory()->create(), 'sanctum')
            ->postJson("/api/carts/{$cart->id}/remind")
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('cart_communications', [
            'cart_id' => $cart->id,
            'type' => 'manual',
        ]);
    }

    public function test_versions_count_in_carts_list(): void
    {
        $client = $this->client();
        // Две корзины одного клиента → versions_count = 2.
        $this->cart($client, 'abandoned', now()->subDay(), ['recovery_token' => 'v1-'.uniqid()]);
        $this->cart($client, 'ordered', now(), ['ordered_at' => now()]);

        $response = $this->actingAs(\App\Models\User::factory()->create(), 'sanctum')->getJson('/api/carts?per_page=50');
        $response->assertOk();

        $row = collect($response->json('data.data'))
            ->firstWhere(fn ($r) => ($r['customer']['email'] ?? null) === $client->email);

        $this->assertNotNull($row);
        $this->assertGreaterThanOrEqual(2, $row['versions_count']);
    }

    // ===================== Промокод на шаге 2 (фаза 2) =====================

    private function enablePromo(): void
    {
        config([
            'abandoned_cart.promo.enabled' => true,
            'abandoned_cart.promo.step' => 2,
            'abandoned_cart.promo.discount_type' => 'percentage',
            'abandoned_cart.promo.discount_amount' => 10,
            'abandoned_cart.promo.ttl_days' => 7,
            'abandoned_cart.promo.code_prefix' => 'CART',
        ]);
    }

    public function test_step2_issues_promo_code_when_enabled(): void
    {
        Queue::fake();
        $this->enablePromo();

        $client = $this->client(['email' => 'promo@example.com']);
        // abandoned_at 73ч назад → due и шаг 1 (0ч), и шаг 2 (48ч).
        $cart = $this->cart($client, 'abandoned', now()->subHours(73), [
            'abandoned_at' => now()->subHours(73),
            'recovery_token' => 'tok'.uniqid(),
        ]);

        $this->service()->processChain();

        $cart->refresh();
        $this->assertNotNull($cart->recovery_promo_code);
        $this->assertDatabaseHas('promo_codes', [
            'code' => $cart->recovery_promo_code,
            'max_uses' => 1,
            'is_active' => 1,
            'applies_to_all_clients' => 1,
        ]);
    }

    public function test_promo_code_not_regenerated_on_repeat(): void
    {
        Queue::fake();
        $this->enablePromo();

        $client = $this->client(['email' => 'promo2@example.com']);
        $cart = $this->cart($client, 'abandoned', now()->subHours(73), [
            'abandoned_at' => now()->subHours(73),
            'recovery_token' => 'tok'.uniqid(),
        ]);

        $this->service()->processChain();
        $cart->refresh();
        $code = $cart->recovery_promo_code;
        $this->assertNotNull($code);
        $this->assertSame(1, \App\Models\PromoCode::where('code', $code)->count());

        // Повторный прогон не плодит новые промокоды (шаг 2 уже отправлен).
        $this->service()->processChain();
        $this->assertSame(1, \App\Models\PromoCode::where('code', $code)->count());
    }

    public function test_no_promo_code_when_disabled(): void
    {
        Queue::fake();
        config(['abandoned_cart.promo.enabled' => false]);

        $client = $this->client(['email' => 'promo3@example.com']);
        $cart = $this->cart($client, 'abandoned', now()->subHours(73), [
            'abandoned_at' => now()->subHours(73),
            'recovery_token' => 'tok'.uniqid(),
        ]);

        $this->service()->processChain();

        $cart->refresh();
        $this->assertNull($cart->recovery_promo_code);
    }

    // ── Оплата заказа и напоминания о брошенной корзине ──────────────────────────

    /** @param array<int, array{0: Product, 1: int}> $lines */
    private function cartWith(Client $client, ?string $status, \DateTimeInterface $activity, array $lines, array $extra = []): Cart
    {
        $cart = Cart::create(array_merge([
            'client_id' => $client->id,
            'status' => $status,
            'created_at' => $activity,
            'updated_at' => $activity,
            'total' => 0,
            'total_original' => 0,
            'total_discount' => 0,
        ], $extra));

        $sum = 0;
        foreach ($lines as [$product, $qty]) {
            $cart->items()->create([
                'product_id' => $product->id,
                'quantity' => $qty,
                'price' => 1990,
                'price_original' => 1990,
                'total' => 1990 * $qty,
                'total_original' => 1990 * $qty,
                'total_discount' => 0,
            ]);
            $sum += 1990 * $qty;
        }
        $cart->forceFill(['total' => $sum, 'total_original' => $sum])->save();

        return $cart->fresh('items');
    }

    /** @param array<int, array{0: Product, 1: int}> $lines */
    private function orderFor(Client $client, array $lines, \DateTimeInterface $createdAt, string $paymentStatus = 'paid'): Order
    {
        $order = Order::create([
            'order_number' => 'TEST-'.uniqid(),
            'client_id' => $client->id,
            'status' => 'processing',
            'payment_status' => $paymentStatus,
            'total_amount' => 1990,
        ]);
        foreach ($lines as [$product, $qty]) {
            $order->items()->create(['product_id' => $product->id, 'quantity' => $qty, 'price' => 1990]);
        }
        $order->forceFill(['created_at' => $createdAt])->save();

        return $order;
    }

    public function test_cart_equal_to_a_paid_order_is_marked_ordered_and_gets_no_reminder(): void
    {
        Queue::fake();
        config(['abandoned_cart.post_purchase_quiet_hours' => 0]);

        $client = $this->client(['email' => 'paid-equal@example.com']);
        $bought = $this->product();
        $this->orderFor($client, [[$bought, 1]], now()->subMinutes(5));
        $cart = $this->cartWith($client, 'abandoned', now()->subMinutes(120), [[$bought, 1]], [
            'abandoned_at' => now()->subMinutes(100),
            'recovery_token' => 'tok'.uniqid(),
        ]);

        $result = $this->service()->processChain();

        $this->assertSame(0, $result['sent']);
        Queue::assertNothingPushed();
        $this->assertSame('ordered', $cart->fresh()->status);
    }

    public function test_purchased_items_are_removed_from_the_cart_and_not_listed_in_the_reminder(): void
    {
        Queue::fake();
        config(['abandoned_cart.post_purchase_quiet_hours' => 0]);

        $client = $this->client(['email' => 'paid-partial@example.com']);
        $bought = $this->product();
        $left = $this->product();
        // Заказ оплачен, затем сайт сохранил на сервере корзину целиком (купленное + оставшееся).
        $this->orderFor($client, [[$bought, 2]], now()->subMinutes(200));
        $cart = $this->cartWith($client, 'abandoned', now()->subMinutes(190), [[$bought, 2], [$left, 1]], [
            'abandoned_at' => now()->subMinutes(100),
            'recovery_token' => 'tok'.uniqid(),
        ]);

        $result = $this->service()->processChain();

        $this->assertSame(1, $result['sent']);
        $cart->refresh();
        $this->assertSame(1, $cart->items()->count());
        $this->assertSame($left->id, $cart->items()->first()->product_id);
        $this->assertEquals(1990, $cart->total);
        $comm = CartCommunication::where('cart_id', $cart->id)->firstOrFail();
        $this->assertStringContainsString($left->name, (string) $comm->body);
        $this->assertStringNotContainsString($bought->name, (string) $comm->body);
    }

    public function test_purchased_quantity_is_subtracted_from_the_cart_line(): void
    {
        Queue::fake();
        config(['abandoned_cart.post_purchase_quiet_hours' => 0]);

        $client = $this->client(['email' => 'paid-qty@example.com']);
        $product = $this->product();
        $other = $this->product();
        $this->orderFor($client, [[$product, 2]], now()->subMinutes(200));
        $cart = $this->cartWith($client, 'abandoned', now()->subMinutes(190), [[$product, 3], [$other, 1]], [
            'abandoned_at' => now()->subMinutes(100),
            'recovery_token' => 'tok'.uniqid(),
        ]);

        $this->service()->processChain();

        $line = $cart->items()->where('product_id', $product->id)->firstOrFail();
        $this->assertSame(1, (int) $line->quantity);
        $this->assertEquals(1990, $line->total);
        $this->assertEquals(3980, $cart->fresh()->total);
    }

    public function test_cart_created_before_the_order_is_not_trimmed(): void
    {
        Queue::fake();
        config(['abandoned_cart.post_purchase_quiet_hours' => 0]);

        $client = $this->client(['email' => 'paid-later@example.com']);
        $product = $this->product();
        $other = $this->product();
        $cart = $this->cartWith($client, 'abandoned', now()->subMinutes(300), [[$product, 1], [$other, 1]], [
            'abandoned_at' => now()->subMinutes(200),
            'recovery_token' => 'tok'.uniqid(),
        ]);
        // Заказ оформлен позже корзины: позиции корзины не трогаем.
        $this->orderFor($client, [[$product, 1]], now()->subMinutes(10));

        $this->service()->processChain();

        $this->assertSame(2, $cart->items()->count());
    }

    public function test_unpaid_order_does_not_trim_the_cart(): void
    {
        Queue::fake();
        config(['abandoned_cart.post_purchase_quiet_hours' => 0]);

        $client = $this->client(['email' => 'unpaid@example.com']);
        $product = $this->product();
        $this->orderFor($client, [[$product, 1]], now()->subMinutes(200), 'pending');
        $cart = $this->cartWith($client, 'abandoned', now()->subMinutes(190), [[$product, 1]], [
            'abandoned_at' => now()->subMinutes(100),
            'recovery_token' => 'tok'.uniqid(),
        ]);

        $result = $this->service()->processChain();

        $this->assertSame(1, $result['sent']);
        $this->assertSame(1, $cart->items()->count());
        $this->assertNotSame('ordered', $cart->fresh()->status);
    }

    public function test_other_clients_paid_order_does_not_affect_the_cart(): void
    {
        Queue::fake();
        config(['abandoned_cart.post_purchase_quiet_hours' => 0]);

        $client = $this->client(['email' => 'mine@example.com']);
        $stranger = $this->client(['email' => 'stranger@example.com']);
        $product = $this->product();
        $this->orderFor($stranger, [[$product, 1]], now()->subMinutes(200));
        $cart = $this->cartWith($client, 'abandoned', now()->subMinutes(190), [[$product, 1]], [
            'abandoned_at' => now()->subMinutes(100),
            'recovery_token' => 'tok'.uniqid(),
        ]);

        $result = $this->service()->processChain();

        $this->assertSame(1, $result['sent']);
        $this->assertSame(1, $cart->items()->count());
    }

    public function test_cart_is_not_abandoned_during_quiet_period_after_payment(): void
    {
        config(['abandoned_cart.post_purchase_quiet_hours' => 24]);

        $client = $this->client(['email' => 'quiet@example.com']);
        $bought = $this->product();
        $left = $this->product();
        $this->orderFor($client, [[$bought, 1]], now()->subHours(2));
        $cart = $this->cartWith($client, 'active', now()->subMinutes(45), [[$left, 1]]);

        $this->assertSame(0, $this->service()->markAbandonedCarts());
        $this->assertNull($cart->fresh()->abandoned_at);
    }

    public function test_no_reminders_during_quiet_period_and_chain_start_is_shifted_to_its_end(): void
    {
        Queue::fake();
        config(['abandoned_cart.post_purchase_quiet_hours' => 24]);

        $client = $this->client(['email' => 'quiet2@example.com']);
        $left = $this->product();
        $order = $this->orderFor($client, [[$this->product(), 1]], now()->subHours(2));
        $cart = $this->cartWith($client, 'abandoned', now()->subMinutes(300), [[$left, 1]], [
            'abandoned_at' => now()->subMinutes(200),
            'recovery_token' => 'tok'.uniqid(),
        ]);

        $result = $this->service()->processChain();

        $this->assertSame(0, $result['sent']);
        Queue::assertNothingPushed();
        $this->assertEquals(
            $order->fresh()->created_at->copy()->addHours(24)->timestamp,
            $cart->fresh()->abandoned_at->timestamp,
        );
    }

    public function test_after_quiet_period_only_the_first_step_is_sent_not_all_at_once(): void
    {
        Queue::fake();
        config(['abandoned_cart.post_purchase_quiet_hours' => 24]);

        $client = $this->client(['email' => 'quiet3@example.com']);
        $left = $this->product();
        $this->orderFor($client, [[$this->product(), 1]], now()->subHours(2));
        $cart = $this->cartWith($client, 'abandoned', now()->subMinutes(300), [[$left, 1]], [
            'abandoned_at' => now()->subMinutes(200),
            'recovery_token' => 'tok'.uniqid(),
        ]);

        $this->service()->processChain();               // пауза: старт цепочки сдвинут на её конец (+22 ч)
        $this->travel(23)->hours();                      // пауза закончилась час назад, 90 минут ещё не прошло
        $result = $this->service()->processChain();

        $this->assertSame(0, $result['sent']);
        $this->travel(2)->hours();                       // с конца паузы больше 90 минут, второй шаг (23,5 ч) ещё не пора
        $result = $this->service()->processChain();

        $this->assertSame(1, $result['sent']);
        $this->assertSame(1, CartCommunication::where('cart_id', $cart->id)->count());
        $this->assertSame(1, (int) CartCommunication::where('cart_id', $cart->id)->value('step'));
    }

    public function test_quiet_period_can_be_disabled_with_zero_hours(): void
    {
        config(['abandoned_cart.post_purchase_quiet_hours' => 0]);

        $client = $this->client(['email' => 'noquiet@example.com']);
        $this->orderFor($client, [[$this->product(), 1]], now()->subHours(1));
        $cart = $this->cartWith($client, 'active', now()->subMinutes(45), [[$this->product(), 1]]);

        $this->assertSame(1, $this->service()->markAbandonedCarts());
        $this->assertNotNull($cart->fresh()->abandoned_at);
    }

    public function test_unpaid_order_does_not_start_the_quiet_period(): void
    {
        config(['abandoned_cart.post_purchase_quiet_hours' => 24]);

        $client = $this->client(['email' => 'pending@example.com']);
        $this->orderFor($client, [[$this->product(), 1]], now()->subHours(1), 'pending');
        $cart = $this->cartWith($client, 'active', now()->subMinutes(45), [[$this->product(), 1]]);

        $this->assertSame(1, $this->service()->markAbandonedCarts());
        $this->assertNotNull($cart->fresh()->abandoned_at);
    }

    public function test_order_older_than_quiet_period_does_not_block_reminders(): void
    {
        config(['abandoned_cart.post_purchase_quiet_hours' => 24]);

        $client = $this->client(['email' => 'old-order@example.com']);
        $this->orderFor($client, [[$this->product(), 1]], now()->subHours(30));
        $cart = $this->cartWith($client, 'active', now()->subMinutes(45), [[$this->product(), 1]]);

        $this->assertSame(1, $this->service()->markAbandonedCarts());
        $this->assertNotNull($cart->fresh()->abandoned_at);
    }
}
