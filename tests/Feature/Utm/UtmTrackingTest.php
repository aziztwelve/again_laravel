<?php

namespace Tests\Feature\Utm;

use App\Models\MarketingChannel;
use App\Models\Client;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\UtmLink;
use App\Models\UtmVisit;
use App\Services\Order\OrderCreationService;
use App\Services\Utm\UtmLinkService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class UtmTrackingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // Приложение резолвит ConversationService на каждом запросе, а его
        // EmailAdapter требует строку mail_settings. В свежей тестовой БД её нет,
        // поэтому создаём заглушку (без неё падает любой HTTP-тест проекта).
        \App\Models\MailSetting::create([
            'mailer' => 'smtp',
            'host' => 'localhost',
            'port' => 25,
            'username' => 'test',
            'password' => 'secret',
            'from_address' => 'test@example.com',
        ]);
    }

    private function channel(array $attrs = []): MarketingChannel
    {
        return MarketingChannel::create(array_merge([
            'name' => 'Instagram',
            'code' => 'ig',
            'is_system' => false,
            'is_active' => true,
            'sort' => 0,
        ], $attrs));
    }

    private function link(MarketingChannel $channel, array $attrs = []): UtmLink
    {
        return UtmLink::create(array_merge([
            'name' => 'Блогер1',
            'marketing_channel_id' => $channel->id,
            'target_url' => 'https://example.com/page',
            'utm_source' => $channel->code,
            'slug' => 'abc12345',
            'is_active' => true,
        ], $attrs));
    }

    private function makeOrder(int $linkId, string $paymentStatus, float $total, ?int $clientId): void
    {
        static $counter = 0;
        $counter++;

        Order::create([
            'order_number' => 'TEST-'.$counter,
            'client_id' => $clientId,
            'status' => 'new',
            'payment_status' => $paymentStatus,
            'total_amount' => $total,
            'utm_link_id' => $linkId,
            'created_at' => now(),
        ]);
    }

    // === Редирект-трекер /go/{slug} ===

    public function test_redirect_tracker_records_visit_sets_cookie_and_redirects(): void
    {
        $channel = $this->channel();
        $link = $this->link($channel, ['slug' => 'go123abc']);

        $response = $this->get('/go/go123abc');

        $response->assertRedirect('https://example.com/page?utm_source=ig');
        $response->assertPlainCookie('utm_link_id', (string) $link->id);

        $this->assertDatabaseCount('utm_visits', 1);
        $this->assertDatabaseHas('utm_visits', ['utm_link_id' => $link->id]);
    }

    public function test_long_referrer_is_cut_and_does_not_break_the_redirect(): void
    {
        $link = $this->link($this->channel(), ['slug' => 'longref1']);
        $referrer = 'https://l.instagram.com/?u='.str_repeat('я', 600);

        $this->get('/go/longref1', ['referer' => $referrer])
            ->assertRedirect('https://example.com/page?utm_source=ig')
            ->assertPlainCookie('utm_link_id', (string) $link->id);

        $this->assertSame(mb_substr($referrer, 0, 255), UtmVisit::where('utm_link_id', $link->id)->sole()->referrer);
    }

    public function test_redirect_works_even_when_the_visit_cannot_be_saved(): void
    {
        $link = $this->link($this->channel(), ['slug' => 'novisit1']);
        UtmVisit::creating(fn () => throw new \RuntimeException('visit is not saved'));

        $this->get('/go/novisit1')
            ->assertRedirect('https://example.com/page?utm_source=ig')
            ->assertPlainCookie('utm_link_id', (string) $link->id);
        $this->assertSame(0, UtmVisit::where('utm_link_id', $link->id)->count());
    }

    public function test_long_link_tracker_records_visit_and_returns_to_canonical_long_url(): void
    {
        $channel = $this->channel();
        $link = $this->link($channel, [
            'slug' => 'long1234',
            'utm_campaign' => 'summer_sale',
        ]);

        $response = $this->get('/api/public/utm/track/long1234');

        $response->assertRedirect('https://example.com/page?utm_source=ig&utm_campaign=summer_sale');
        $response->assertPlainCookie('utm_link_id', (string) $link->id);
        $this->assertDatabaseHas('utm_visits', ['utm_link_id' => $link->id]);
        $this->assertSame(
            'https://example.com/page?utm_source=ig&utm_campaign=summer_sale&utm_link=long1234',
            $link->default_url
        );
    }

    public function test_redirect_tracker_redirects_inactive_slug_to_home_and_returns_404_for_unknown_slug(): void
    {
        config(['utm.tracking_base_url' => 'https://example.com']);

        $channel = $this->channel();
        $this->link($channel, ['slug' => 'inactive1', 'is_active' => false]);

        $this->get('/go/inactive1')->assertRedirect('https://example.com/');
        $this->get('/go/missing999')->assertNotFound();

        $this->assertDatabaseCount('utm_visits', 0);
    }

    public function test_link_creation_canonicalizes_product_uuid_target_url_to_slug(): void
    {
        $channel = $this->channel();
        $product = Product::create([
            'name' => 'Body Again',
            'uuid' => '4faf546a-296c-11ef-0a80-1399003bc2b3',
            'is_active' => true,
        ]);
        $product->update(['slug' => 'menstrualnye-trusy-body-again-1']);

        /** @var UtmLinkService $service */
        $service = app(UtmLinkService::class);

        $link = $service->create([
            'name' => 'VK Body',
            'marketing_channel_id' => $channel->id,
            'target_url' => 'https://shop.example.com/catalog/'.$product->uuid.'?color=black',
            'utm_medium' => 'ver1',
        ]);

        $this->assertSame(
            'https://shop.example.com/catalog/menstrualnye-trusy-body-again-1?color=black',
            $link->target_url
        );
    }

    public function test_link_creation_replaces_retired_storefront_domain(): void
    {
        // Прежние хосты живут в конфиге (LEGACY_HOSTS), домен не зашит в код.
        config([
            'app.frontend_url' => 'https://shop.example.com',
            'app.legacy_hosts' => ['old.example.com'],
        ]);

        $channel = $this->channel();

        /** @var UtmLinkService $service */
        $service = app(UtmLinkService::class);

        $link = $service->create([
            'name' => 'Old domain',
            'marketing_channel_id' => $channel->id,
            'target_url' => 'https://old.example.com/catalog?foo=bar',
            'utm_medium' => 'manual',
        ]);

        $this->assertSame('https://shop.example.com/catalog?foo=bar', $link->target_url);
    }

    public function test_redirect_tracker_canonicalizes_legacy_host_stored_before_migration(): void
    {
        config([
            'app.frontend_url' => 'https://shop.example.com',
            'app.legacy_hosts' => ['old.example.com'],
        ]);

        $channel = $this->channel();

        // Строка сохранена до переезда: хост уже выведен из эксплуатации.
        $link = $this->link($channel, [
            'slug' => 'legacy01',
            'target_url' => 'https://old.example.com/catalog',
            'utm_medium' => 'manual',
        ]);

        $this->get('/go/legacy01')->assertRedirect(
            'https://shop.example.com/catalog?utm_source=ig&utm_medium=manual'
        );

        // Сама запись в БД не меняется — её лечит `php artisan urls:canonicalize`.
        $this->assertSame('https://old.example.com/catalog', $link->fresh()->target_url);
    }

    // === Атрибуция заказа к метке (utm_link_id из orderData → заказ) ===

    public function test_order_creation_persists_utm_link_id(): void
    {
        $channel = $this->channel();
        $link = $this->link($channel);

        /** @var OrderCreationService $service */
        $service = app(OrderCreationService::class);

        $order = $service->createOrder([
            'status' => 'new',
            'payment_status' => 'pending',
            'total' => 1500,
            'utm_link_id' => $link->id,
            'items' => [],
        ], null);

        $this->assertSame($link->id, $order->utm_link_id);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'utm_link_id' => $link->id,
        ]);
    }

    public function test_order_creation_copies_utm_params_from_link(): void
    {
        $link = $this->link($this->channel(), ['utm_campaign' => 'sadovskaya', 'utm_medium' => '']);

        $order = app(OrderCreationService::class)->createOrder([
            'status' => 'new',
            'payment_status' => 'pending',
            'total' => 1500,
            'utm_link_id' => $link->id,
            'items' => [],
        ], null);

        $fresh = $order->fresh();
        $this->assertSame('ig', $fresh->utm_source);
        $this->assertSame('sadovskaya', $fresh->utm_campaign);
        $this->assertNull($fresh->utm_medium);
        $this->assertNull($fresh->utm_content);
    }

    public function test_order_without_link_keeps_utm_params_empty(): void
    {
        $order = app(OrderCreationService::class)->createOrder([
            'status' => 'new',
            'payment_status' => 'pending',
            'total' => 1500,
            'items' => [],
        ], null);

        $this->assertNull($order->fresh()->utm_source);
        $this->assertNull($order->fresh()->utm_link_id);
    }

    public function test_admin_order_source_falls_back_to_link_params_for_old_orders(): void
    {
        $channel = $this->channel(['name' => 'Instagram']);
        $link = $this->link($channel, ['name' => 'Дарья Садовская', 'utm_campaign' => 'sadovskaya']);

        // Заказ создан до того, как параметры метки стали копироваться: в нём только utm_link_id.
        $this->makeOrder($link->id, 'paid', 4034, null);
        $order = Order::query()->where('utm_link_id', $link->id)->firstOrFail();
        $this->assertNull($order->utm_source);

        $format = new \ReflectionMethod(\App\Http\Controllers\Api\Admin\OrderViewController::class, 'formatSource');
        $source = $format->invoke(app(\App\Http\Controllers\Api\Admin\OrderViewController::class), $order);

        $this->assertSame('Дарья Садовская (Instagram)', $source['utm_link']);
        $this->assertSame('ig', $source['utm_source']);
        $this->assertSame('sadovskaya', $source['utm_campaign']);

        // Метку удалили, заказ всё равно показывает, откуда пришёл.
        $link->delete();
        $source = $format->invoke(app(\App\Http\Controllers\Api\Admin\OrderViewController::class), $order->fresh());
        $this->assertSame('sadovskaya', $source['utm_campaign']);
    }

    public function test_backfill_migration_copies_link_params_only_into_orders_with_empty_utm(): void
    {
        $link = $this->link($this->channel(), ['utm_campaign' => 'sadovskaya']);
        $this->makeOrder($link->id, 'paid', 100, null);
        $this->makeOrder($link->id, 'paid', 200, null);
        $kept = Order::query()->where('total_amount', 200)->firstOrFail();
        $kept->forceFill(['utm_source' => 'manual', 'utm_campaign' => 'other'])->save();

        (require base_path('database/migrations/2026_11_30_100000_backfill_order_utm_fields_from_links.php'))->up();

        $filled = Order::query()->where('total_amount', 100)->firstOrFail();
        $this->assertSame('ig', $filled->utm_source);
        $this->assertSame('sadovskaya', $filled->utm_campaign);
        $this->assertSame('manual', $kept->fresh()->utm_source);
        $this->assertSame('other', $kept->fresh()->utm_campaign);
    }

    // === Аналитика: метрики, уникальные посещения, исключение возвратов ===

    public function test_analytics_aggregates_metrics_correctly(): void
    {
        $user = User::factory()->create();
        $channel = $this->channel();
        $link = $this->link($channel);

        // 3 посещения, но 2 уникальных visitor_hash.
        foreach (['hashA', 'hashA', 'hashB'] as $hash) {
            UtmVisit::create([
                'utm_link_id' => $link->id,
                'visited_at' => now(),
                'visitor_hash' => $hash,
            ]);
        }

        // paid 1000 (client1), pending 500 (client2), refunded 300 (client1)
        $client1 = Client::factory()->create();
        $client2 = Client::factory()->create();
        $this->makeOrder($link->id, 'paid', 1000, $client1->id);
        $this->makeOrder($link->id, 'pending', 500, $client2->id);
        $this->makeOrder($link->id, 'refunded', 300, $client1->id);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/analytics/utm?preset=all');

        $response->assertOk();

        $row = collect($response->json('rows'))->firstWhere('link_id', $link->id);

        $this->assertNotNull($row);
        $this->assertSame(2, $row['visits']);             // уникальные посещения
        $this->assertSame(3, $row['orders']);             // все заказы
        $this->assertEquals(1800, $row['orders_amount']); // оборот (вкл. возврат)
        $this->assertSame(1, $row['purchases']);          // только paid
        $this->assertEquals(1000, $row['purchases_amount']); // сумма paid
        $this->assertSame(2, $row['clients']);            // distinct client_id
        $this->assertEquals(150, $row['cr_order']);       // 3/2*100
        $this->assertEquals(33.3, $row['cr_purchase']);   // 1/3*100
    }

    public function test_analytics_filters_by_multiple_link_ids(): void
    {
        $user = User::factory()->create();
        $channel = $this->channel();

        $linkA = $this->link($channel, ['name' => 'A', 'slug' => 'slug-a']);
        $linkB = $this->link($channel, ['name' => 'B', 'slug' => 'slug-b']);
        $linkC = $this->link($channel, ['name' => 'C', 'slug' => 'slug-c']);

        foreach ([$linkA, $linkB, $linkC] as $l) {
            UtmVisit::create([
                'utm_link_id' => $l->id,
                'visited_at' => now(),
                'visitor_hash' => 'h'.$l->id,
            ]);
        }

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/analytics/utm?preset=all&link_ids[]='.$linkA->id.'&link_ids[]='.$linkC->id);

        $response->assertOk();

        $ids = collect($response->json('rows'))->pluck('link_id')->sort()->values()->all();
        $this->assertSame([$linkA->id, $linkC->id], $ids);
    }

    public function test_analytics_backward_compatible_single_link_id(): void
    {
        $user = User::factory()->create();
        $channel = $this->channel();

        $linkA = $this->link($channel, ['name' => 'A', 'slug' => 'bc-a']);
        $this->link($channel, ['name' => 'B', 'slug' => 'bc-b']);

        UtmVisit::create([
            'utm_link_id' => $linkA->id,
            'visited_at' => now(),
            'visitor_hash' => 'h',
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/analytics/utm?preset=all&link_id='.$linkA->id);

        $response->assertOk();

        $ids = collect($response->json('rows'))->pluck('link_id')->all();
        $this->assertSame([$linkA->id], $ids);
    }

    public function test_analytics_pie_uses_distinct_clients(): void
    {
        $user = User::factory()->create();
        $channel = $this->channel();
        $link = $this->link($channel);

        $this->makeOrder($link->id, 'paid', 1000, Client::factory()->create()->id);
        $this->makeOrder($link->id, 'paid', 1000, Client::factory()->create()->id);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/analytics/utm?preset=all');

        $response->assertOk();
        $pie = $response->json('pie');

        $this->assertContains(2, $pie['data']);
    }

    // === CRUD ===

    public function test_cannot_delete_system_channel(): void
    {
        $user = User::factory()->create();
        $systemChannel = $this->channel(['code' => 'sys', 'is_system' => true]);

        $this->actingAs($user, 'sanctum')
            ->deleteJson("/api/utm/marketing-channels/{$systemChannel->id}")
            ->assertStatus(422);

        $this->assertDatabaseHas('marketing_channels', ['id' => $systemChannel->id]);
    }

    public function test_can_create_link_with_generated_slug_and_tracking_url(): void
    {
        $user = User::factory()->create();
        $channel = $this->channel();

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/utm/links', [
            'name' => 'Тест метка',
            'marketing_channel_id' => $channel->id,
            'target_url' => 'https://example.com/landing',
        ]);

        $response->assertStatus(201);
        $data = $response->json('data');

        $this->assertNotEmpty($data['slug']);
        $this->assertSame('ig', $data['utm_source']); // из кода канала
        $this->assertStringContainsString('/go/'.$data['slug'], $data['tracking_url']);
    }

    public function test_can_soft_delete_link(): void
    {
        $user = User::factory()->create();
        $channel = $this->channel();
        $link = $this->link($channel);

        $this->actingAs($user, 'sanctum')
            ->deleteJson("/api/utm/links/{$link->id}")
            ->assertOk();

        $this->assertSoftDeleted('utm_links', ['id' => $link->id]);
    }

    public function test_target_url_host_is_restricted_when_allowlist_configured(): void
    {
        config(['utm.allowed_target_hosts' => ['example.com']]);

        $user = User::factory()->create();
        $channel = $this->channel();

        // Сторонний домен → отклоняется.
        $this->actingAs($user, 'sanctum')->postJson('/api/utm/links', [
            'name' => 'Левая ссылка',
            'marketing_channel_id' => $channel->id,
            'target_url' => 'https://evil.com/phishing',
        ])->assertStatus(422)->assertJsonValidationErrors('target_url');

        // Разрешённый домен → проходит.
        $this->actingAs($user, 'sanctum')->postJson('/api/utm/links', [
            'name' => 'Своя ссылка',
            'marketing_channel_id' => $channel->id,
            'target_url' => 'https://example.com/landing',
        ])->assertStatus(201);
    }
}
