<?php

namespace Tests\Feature\PromoCode;

use App\Models\Client;
use App\Models\Order;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Order\OrderUsageService;
use App\Services\PromoCode\PromoCodeValidationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Опция промокода «1 раз на пользователя»: только после входа в аккаунт, повтор ищется по почте (заказы гостя и другой
 * аккаунт с той же почтой тоже считаются). Без опции правила прежние.
 */
class OncePerClientPromoCodeTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        // Оформление заказа не должно ходить в МойСклад и рассылать сообщения.
        Bus::fake([\App\Jobs\SyncOrderToMoySkladJob::class, \App\Services\Notifications\Jobs\SendNotificationJob::class]);
    }

    private function client(?string $email = 'auto'): Client
    {
        return Client::create([
            'email' => $email === 'auto' ? 'once-'.uniqid().'@example.com' : $email,
            'password' => bcrypt('secret'),
        ]);
    }

    private function promo(array $attributes = []): PromoCode
    {
        return PromoCode::create(array_merge([
            'code' => 'ONCE'.strtoupper(uniqid()),
            'discount_amount' => 10,
            'discount_type' => 'percentage',
            'discount_behavior' => PromoCode::DISCOUNT_BEHAVIOR_STACK,
            'starts_at' => now()->subDay(),
            'expires_at' => now()->addDay(),
            'once_per_client' => true,
            'is_active' => true,
            'type' => 'all',
            'customer_type' => PromoCode::CUSTOMER_TYPE_ALL,
            'applies_to_all_clients' => true,
            'applies_to_all_products' => true,
        ], $attributes));
    }

    private function product(): Product
    {
        return Product::create([
            'name' => 'Once product '.uniqid(), 'slug' => 'once-product-'.uniqid(), 'price' => 1000,
            'currency' => 'RUB', 'is_active' => true, 'has_variants' => false, 'stock_quantity' => 50,
        ]);
    }

    private function usedOrder(PromoCode $promo, Client $client, ?string $orderEmail = null): Order
    {
        $order = Order::factory()->create([
            'client_id' => $client->id, 'status' => 'new', 'email' => $orderEmail, 'promo_code_id' => $promo->id,
        ]);
        $promo->usages()->create(['client_id' => $client->id, 'order_id' => $order->id, 'discount_amount' => 100]);

        return $order;
    }

    private function check(PromoCode $promo, ?Client $client, bool $staff = false): array
    {
        return app(PromoCodeValidationService::class)->validate($promo->code, $client, $staff);
    }

    private function cartUrl(PromoCode $promo, array $extra = []): string
    {
        return '/api/promo-codes/validate?'.http_build_query([
            'code' => $promo->code, 'product_ids' => [$this->product()->id => ''],
        ] + $extra);
    }

    private function checkoutPayload(PromoCode $promo, string $email): array
    {
        return [
            'delivery_address' => ['country' => 'Россия', 'city' => 'Москва', 'address' => 'Тестовая улица, 1'],
            'user' => ['first_name' => 'Тест', 'last_name' => 'Покупатель', 'phone' => '+79990000000', 'email' => $email],
            'recipient' => ['first_name' => 'Тест', 'last_name' => 'Покупатель', 'phone' => '+79990000000'],
            'items' => [['product_id' => $this->product()->id, 'quantity' => 1, 'price' => 1000]],
            'promo_code' => $promo->code,
        ];
    }

    public function test_a_guest_has_to_sign_in_and_without_the_option_nothing_changes(): void
    {
        $this->getJson($this->cartUrl($this->promo()))->assertStatus(400)->assertJsonPath('code', 'PROMO_REQUIRES_AUTH');
        $this->assertSame('PROMO_REQUIRES_AUTH', $this->check($this->promo(), null)['code']);

        $regular = $this->promo(['once_per_client' => false]);
        $this->getJson($this->cartUrl($regular))->assertOk();
        $this->assertTrue($this->check($regular, null)['success']);
    }

    public function test_the_first_order_goes_through_and_the_second_is_rejected(): void
    {
        $client = $this->client();
        $promo = $this->promo();
        Sanctum::actingAs($client);

        $this->getJson($this->cartUrl($promo))->assertOk();
        $this->postJson('/api/public/orders', $this->checkoutPayload($promo, $client->email))->assertSuccessful();
        $this->assertSame(1, $promo->usages()->where('client_id', $client->id)->count());

        $this->getJson($this->cartUrl($promo))->assertStatus(400)->assertJsonPath('code', 'PROMO_ALREADY_USED');
        $this->postJson('/api/public/orders', $this->checkoutPayload($promo, $client->email))->assertStatus(422);
        $this->assertSame(1, $promo->usages()->count());

        // Другой покупатель свой раз не потерял.
        $this->assertTrue($this->check($promo, $this->client())['success']);
    }

    public function test_checkout_as_a_guest_is_rejected(): void
    {
        $promo = $this->promo();

        $this->postJson('/api/public/orders', $this->checkoutPayload($promo, 'once-guest@example.com'))->assertStatus(422);
        $this->assertSame(0, $promo->usages()->count());
    }

    public function test_the_same_email_counts_in_a_guest_order_and_in_another_account(): void
    {
        $email = 'once-same-'.uniqid().'@example.com';

        // Заказ привязан к другому клиенту (например, найден по телефону), но оформлен на эту почту.
        $promo = $this->promo();
        $this->usedOrder($promo, $this->client(), strtoupper($email));
        $client = $this->client($email);
        $this->assertSame('PROMO_ALREADY_USED', $this->check($promo, $client)['code']);

        // Без опции прежнее правило: считается только сам аккаунт.
        $promo->update(['once_per_client' => false]);
        $this->assertTrue($this->check($promo->fresh(), $client)['success']);
    }

    public function test_a_deleted_account_with_the_same_email_still_counts(): void
    {
        $promo = $this->promo();
        $old = $this->client();
        $email = $old->email;
        $this->usedOrder($promo, $old);
        $old->delete();

        $again = new Client(['email' => $email]);
        $again->id = 0;

        $this->assertSame('PROMO_ALREADY_USED', $this->check($promo, $again)['code']);
    }

    public function test_an_account_without_an_email_is_asked_for_it(): void
    {
        $client = $this->client(null);

        $this->assertSame('PROMO_REQUIRES_EMAIL', $this->check($this->promo(), $client)['code']);
    }

    public function test_a_cancelled_order_gives_the_use_back(): void
    {
        $client = $this->client();
        $promo = $this->promo();
        $order = $this->usedOrder($promo, $client);
        $this->assertFalse($this->check($promo, $client)['success']);

        app(OrderUsageService::class)->releasePromoCode($order);

        $this->assertTrue($this->check($promo, $client)['success']);
    }

    public function test_a_manager_follows_the_same_limit_and_can_recheck_the_same_order(): void
    {
        $client = $this->client();
        $promo = $this->promo();
        $order = $this->usedOrder($promo, $client);
        $this->assertSame('PROMO_ALREADY_USED', $this->check($promo, $client, true)['code']);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson($this->cartUrl($promo))->assertStatus(400)->assertJsonPath('code', 'PROMO_REQUIRES_CLIENT');
        $this->getJson($this->cartUrl($promo, ['client_id' => $client->id]))->assertStatus(400)
            ->assertJsonPath('code', 'PROMO_ALREADY_USED');
        $this->getJson($this->cartUrl($promo, ['client_id' => $client->id, 'order_id' => $order->id]))->assertOk();
    }

    public function test_the_profile_list_hides_a_code_used_with_the_same_email(): void
    {
        $client = $this->client();
        $free = $this->promo();
        $spent = $this->promo();
        $this->usedOrder($spent, $this->client(), $client->email);
        Sanctum::actingAs($client);

        $ids = collect($this->getJson('/api/promo-code-clients/available-promo-codes?client_id='.$client->id)->assertOk()->json('data'))
            ->pluck('id');

        $this->assertTrue($ids->contains($free->id));
        $this->assertFalse($ids->contains($spent->id));
    }

    public function test_the_admin_form_saves_the_option_and_refuses_it_for_guests(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $payload = [
            'code' => 'ONCE'.strtoupper(uniqid()), 'discount_amount' => 10, 'discount_type' => 'percentage',
            'discount_behavior' => 'stack', 'is_unlimited' => '1', 'is_active' => '1', 'customer_type' => 'all',
            'type' => 'all', 'applies_to_all_clients' => '1', 'once_per_client' => '1',
        ];

        $id = $this->postJson('/api/promo-codes', $payload)->assertCreated()->json('data.id');
        $this->assertTrue(PromoCode::find($id)->once_per_client);

        $this->putJson('/api/promo-codes/'.$id, ['customer_type' => 'guest'] + $payload)
            ->assertStatus(422)->assertJsonValidationErrors('once_per_client');

        $this->putJson('/api/promo-codes/'.$id, ['once_per_client' => '0'] + $payload)->assertOk();
        $this->assertFalse(PromoCode::find($id)->once_per_client);
    }
}
