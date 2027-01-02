<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\EnsureStaff;
use App\Models\Client;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Админские маршруты и каналы закрыты для токена покупателя, личный кабинет работает. */
class StaffOnlyApiTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Маршруты, доступные любому вошедшему, включая покупателя. Каждый обязан сам ограничивать
     * данные владельцем токена. Новый маршрут сюда — только осознанно.
     */
    private const OPEN_TO_CUSTOMERS = [
        'GET api/client-user',
        'GET api/orders/user',
        'GET api/orders/{order}',
        'PUT api/clients/update-profile',
        'PUT api/clients/update-delivery-address',
        'GET api/promo-code-clients/available-promo-codes',
        'GET api/favorites',
        'POST api/favorites/add',
        'POST api/favorites/sync',
        // Отзывы: права сотрудника проверяет сам ReviewController.
        'POST api/reviews',
        'POST api/reviews/{review}/publish',
        'POST api/reviews/{review}/unpublish',
        'POST api/reviews/{review}/respond',
        'DELETE api/reviews/{review}',
        'POST api/reviews/{review}/like',
        'DELETE api/reviews/{review}/unlike',
        // Вход и пароль владельца токена.
        'GET api/verify-email',
        'GET api/verify-email/{id}/{hash}',
        'POST api/email/verification-notification',
        'POST api/confirm-password',
        'PUT api/password',
        'POST api/logout',
        // Каждый канал проверяет доступ в routes/channels.php.
        'GET broadcasting/auth',
        'POST broadcasting/auth',
    ];

    private function customer(): Client
    {
        $client = Client::create(['email' => 'staff-only-'.uniqid().'@example.test']);
        $client->profile()->create(['first_name' => 'Анна', 'last_name' => 'Покупатель']);

        return $client;
    }

    private function asToken(Client|User $actor): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$actor->createToken('authToken')->plainTextToken);
    }

    private function order(Client $client): Order
    {
        return Order::create([
            'order_number' => 'SO-'.uniqid(), 'status' => 'new', 'payment_status' => 'pending',
            'total_amount' => 1, 'client_id' => $client->id,
        ]);
    }

    public function test_every_signed_in_route_is_staff_only_except_the_list(): void
    {
        $open = [];
        $staffOnly = 0;
        foreach (Route::getRoutes() as $route) {
            $middleware = app('router')->gatherRouteMiddleware($route);
            if (! collect($middleware)->contains(fn ($m) => is_string($m) && str_contains($m, 'Authenticate:sanctum'))) {
                continue;
            }
            if (in_array(EnsureStaff::class, $middleware, true)) {
                $staffOnly++;

                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $open[] = $method.' '.$route->uri();
            }
        }

        $this->assertEqualsCanonicalizing(self::OPEN_TO_CUSTOMERS, array_values(array_unique($open)));
        $this->assertGreaterThan(200, $staffOnly);
    }

    public function test_customer_is_refused_and_staff_is_not(): void
    {
        $customer = $this->customer();
        $other = $this->customer();
        $staff = User::factory()->create();
        $urls = ['clients', "clients/{$other->id}", 'users', 'roles', 'conversations', 'orders', 'carts', 'promo-codes', 'admin-user'];

        foreach ($urls as $url) {
            $this->asToken($customer)->getJson("/api/{$url}")->assertForbidden();
            $this->asToken($staff)->getJson("/api/{$url}")->assertOk();
        }

        $this->asToken($customer)->postJson('/api/users', ['email' => 'intruder@example.test', 'password' => 'Secret-12345'])->assertForbidden();
        $this->asToken($customer)->putJson("/api/clients/{$other->id}", ['first_name' => 'Взлом'])->assertForbidden();
        $this->asToken($customer)->deleteJson("/api/clients/{$other->id}")->assertForbidden();
        $this->assertSame('Анна', $other->profile->fresh()->first_name);
        $this->assertNotNull(Client::find($other->id));
    }

    public function test_customer_account_keeps_working(): void
    {
        $customer = $this->customer();
        $own = $this->order($customer);
        $foreign = $this->order($this->customer());

        $this->asToken($customer)->getJson('/api/client-user')->assertOk()->assertJsonPath('user.id', $customer->id);
        $orders = $this->asToken($customer)->getJson('/api/orders/user')->assertOk()->getContent();
        $this->assertStringContainsString((string) $own->id, $orders);
        $this->asToken($customer)->getJson("/api/orders/{$own->id}")->assertOk();
        $this->asToken($customer)->getJson("/api/orders/{$foreign->id}")->assertForbidden();
        $this->asToken($customer)->getJson("/api/promo-code-clients/available-promo-codes?client_id={$customer->id}")->assertOk();
        $this->asToken($customer)->putJson('/api/clients/update-profile', ['first_name' => 'Мария', 'last_name' => 'Новая'])->assertOk();
        $this->assertSame('Мария', $customer->profile->fresh()->first_name);
        $this->asToken($customer)->putJson('/api/clients/update-delivery-address', ['delivery_address' => 'ул. Тестовая, 1'])->assertOk();
        $this->asToken($customer)->getJson('/api/favorites')->assertOk();
    }

    public function test_guest_gets_401_and_cannot_register_as_staff(): void
    {
        $this->getJson('/api/clients')->assertUnauthorized();

        $email = 'intruder-'.uniqid().'@example.test';
        $this->postJson('/api/admin-register', [
            'first_name' => 'А', 'email' => $email, 'password' => 'Secret-12345', 'password_confirmation' => 'Secret-12345',
        ])->assertNotFound();
        $this->assertFalse(User::where('email', $email)->exists());
    }

    public function test_live_chat_channels_are_for_staff(): void
    {
        $channels = Broadcast::driver()->getChannels();

        foreach (['conversation.{conversationId}' => [5], 'admin.notifications' => []] as $name => $args) {
            $this->assertFalse($channels[$name]($this->customer(), ...$args), $name);
            $this->assertTrue($channels[$name](User::factory()->create(), ...$args), $name);
        }
    }
}
