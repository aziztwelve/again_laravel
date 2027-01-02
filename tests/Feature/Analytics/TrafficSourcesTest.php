<?php

namespace Tests\Feature\Analytics;

use App\Models\FreeShippingRule;
use App\Models\MarketingChannel;
use App\Models\Order;
use App\Models\Product;
use App\Models\TrafficVisit;
use App\Models\User;
use App\Models\UtmLink;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TrafficSourcesTest extends TestCase
{
    use DatabaseTransactions;

    private const PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148';

    protected function setUp(): void
    {
        parent::setUp();
        FreeShippingRule::query()->update(['is_active' => false]);
        foreach (['traffic_visits', 'traffic_daily_visits', 'traffic_daily_devices'] as $table) {
            DB::table($table)->delete();
        }
    }

    private function visit(array $input, ?string $visitor = null, string $agent = self::PHONE)
    {
        $request = $visitor ? $this->withUnencryptedCookie('visitor_id', $visitor)->withCredentials() : $this;

        return $request->postJson('/api/public/visits', $input, ['User-Agent' => $agent]);
    }

    private function visitor(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function checkout(?string $visitor, array $extra = [], ?int $linkId = null): Order
    {
        $product = Product::create(['name' => 'TS '.uniqid(), 'price' => 1000, 'currency' => 'RUB', 'is_active' => true, 'has_variants' => false, 'stock_quantity' => 10]);
        $person = ['first_name' => 'Тест', 'last_name' => 'Покупатель', 'phone' => '+79990000000'];
        $response = $this->withCredentials()
            ->withUnencryptedCookies(array_filter(['visitor_id' => $visitor, 'utm_link_id' => $linkId ? (string) $linkId : null]))
            ->postJson('/api/public/orders', $extra + [
                'delivery_address' => ['country' => 'Россия', 'city' => 'Москва', 'address' => 'Тестовая улица, 1'],
                'user' => $person + ['email' => 'ts-'.uniqid().'@example.com'],
                'recipient' => $person,
                'items' => [['product_id' => $product->id, 'quantity' => 1, 'price' => 1000]],
                'delivery_method' => ['name' => 'Пункт самовывоза Яндекс.Доставки'],
                'delivery_data' => ['provider' => 'yandex', 'delivery_type' => 'pickup', 'offer_id' => 'ts', 'price' => 390, 'pvz' => ['id' => 'YND-1', 'address' => 'Москва, Тестовая, 1']],
                'payment_method' => 'card_ru',
            ])->assertCreated();

        return Order::findOrFail($response->json('order.id'));
    }

    private function order(string $date, ?string $channel, ?string $subchannel, string $payment = 'paid', float $total = 1000): Order
    {
        $order = Order::create([
            'order_number' => 'TS-'.uniqid(), 'status' => 'new', 'payment_status' => $payment, 'total_amount' => $total,
            'traffic_channel' => $channel, 'traffic_subchannel' => $subchannel,
        ]);
        DB::table('orders')->where('id', $order->id)->update(['created_at' => $date]);

        return $order;
    }

    private function history(string $date, string $channel, ?string $subchannel, int $visits, array $extra = []): void
    {
        DB::table('traffic_daily_visits')->insert($extra + ['date' => $date, 'channel' => $channel, 'subchannel' => $subchannel, 'visits' => $visits]);
    }

    private function link(): UtmLink
    {
        $channel = MarketingChannel::create(['name' => 'Instagram', 'code' => 'ig', 'is_system' => false, 'is_active' => true, 'sort' => 0]);

        return UtmLink::create(['name' => 'Блогер', 'marketing_channel_id' => $channel->id, 'target_url' => 'https://example.com', 'utm_source' => 'ig', 'utm_campaign' => 'blog', 'slug' => 'ts'.random_int(100000, 999999), 'is_active' => true]);
    }

    public function test_visit_is_saved_without_personal_data_and_sets_cookie(): void
    {
        $response = $this->visit(['referrer' => 'https://ya.ru/search?text=secret'])->assertOk();

        $visit = TrafficVisit::sole();
        $this->assertSame(['organic', 'yandex', 'ya.ru', 'mobile'], [$visit->channel, $visit->subchannel, $visit->referrer_domain, $visit->device]);
        $cookie = $response->getCookie('visitor_id', false);
        $this->assertSame($visit->visitor_id, $cookie->getValue());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertStringNotContainsString('secret', json_encode($visit->getAttributes()));
    }

    public function test_same_browser_keeps_its_key_and_forged_key_is_replaced(): void
    {
        $key = $this->visitor();
        $this->visit([], $key)->assertOk();
        $this->visit([], "x' or 1=1")->assertOk();

        $keys = TrafficVisit::orderBy('id')->pluck('visitor_id');
        $this->assertSame($key, $keys[0]);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $keys[1]);
    }

    public function test_robots_and_return_from_payment_are_not_visits(): void
    {
        $this->visit([], null, 'Mozilla/5.0 (compatible; YandexBot/3.0)')->assertOk();
        $this->visit(['referrer' => 'https://auth.robokassa.ru/Merchant'])->assertOk();
        $this->visit(['click' => 'something'])->assertUnprocessable();

        $this->assertSame(0, TrafficVisit::count());
    }

    public function test_order_gets_last_source_and_direct_visit_does_not_overwrite_it(): void
    {
        $key = $this->visitor();
        $this->visit(['referrer' => 'https://l.instagram.com/'], $key);
        $this->visit(['referrer' => 'https://ya.ru/'], $key);
        $this->visit([], $key);

        $order = $this->checkout($key, ['traffic' => ['traffic_channel' => 'adv'], 'traffic_channel' => 'adv']);
        $this->assertSame(['organic', 'yandex', 'ya.ru'], [$order->traffic_channel, $order->traffic_subchannel, $order->referrer_domain]);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/orders/{$order->id}/view")->assertOk()
            ->assertJsonPath('source.channel', 'Органический поиск (SEO)')
            ->assertJsonPath('source.subchannel', 'yandex')
            ->assertJsonPath('source.referrer_domain', 'ya.ru');
    }

    public function test_plain_utm_marks_are_saved_in_the_order(): void
    {
        $key = $this->visitor();
        $this->visit(['utm_source' => 'vk', 'utm_medium' => 'cpc', 'utm_campaign' => 'winter'], $key);

        $order = $this->checkout($key);
        $this->assertSame(['adv', 'vk', 'vk', 'cpc', 'winter'], [$order->traffic_channel, $order->traffic_subchannel, $order->utm_source, $order->utm_medium, $order->utm_campaign]);
    }

    public function test_old_visit_and_unknown_visitor_give_no_source(): void
    {
        $key = $this->visitor();
        $this->visit(['referrer' => 'https://ya.ru/'], $key);
        TrafficVisit::query()->update(['visited_at' => now()->subDays(31)]);

        $this->assertNull($this->checkout($key)->traffic_channel);
        $this->assertNull($this->checkout(null)->traffic_channel);
    }

    public function test_broken_tracking_does_not_block_the_order(): void
    {
        $this->mock(\App\Services\Traffic\TrafficVisitService::class)->shouldReceive('orderAttributes')->andThrow(new \RuntimeException('сбой'));

        $this->assertNull($this->checkout($this->visitor())->traffic_channel);
    }

    public function test_utm_link_still_works_with_and_without_visits(): void
    {
        $link = $this->link();
        $order = $this->checkout(null, [], $link->id);
        $this->assertSame([$link->id, 'social', 'instagram', 'ig', 'blog'], [$order->utm_link_id, $order->traffic_channel, $order->traffic_subchannel, $order->utm_source, $order->utm_campaign]);

        $key = $this->visitor();
        $this->visit(['referrer' => 'https://ya.ru/'], $key);
        $later = $this->checkout($key, [], $link->id);
        $this->assertSame([$link->id, 'organic', 'ig'], [$later->utm_link_id, $later->traffic_channel, $later->utm_source]);
    }

    public function test_report_counts_like_insales(): void
    {
        $this->history('2026-02-10', 'organic', 'yandex', 60, ['referrer_domain' => 'yandex.ru']);
        $this->history('2026-02-10', 'organic', 'google', 30);
        $this->history('2026-02-11', 'direct', null, 10);
        $this->history('2026-02-08', 'organic', 'yandex', 50);
        $this->history('2026-02-09', 'organic', 'yandex', 0);
        DB::table('traffic_daily_devices')->insert([['date' => '2026-02-10', 'device' => 'mobile', 'visits' => 80], ['date' => '2026-02-10', 'device' => 'desktop', 'visits' => 20]]);
        $before = Order::whereBetween('created_at', ['2026-02-10', '2026-02-11 23:59:59'])->count();
        $this->assertSame(0, $before);
        $this->order('2026-02-10 00:00:01', 'organic', 'yandex', 'paid', 3000);
        $this->order('2026-02-11 23:59:59', 'direct', null, 'paid', 1000);
        $this->order('2026-02-10 12:00:00', 'organic', 'google', 'pending', 9000);
        $this->order('2026-02-10 12:00:00', null, null, 'paid', 7000);
        $this->order('2026-02-08 12:00:00', 'organic', 'yandex', 'paid', 2000);
        $this->order('2026-02-10 12:00:00', 'organic', 'yandex')->delete();

        Sanctum::actingAs(User::factory()->create());
        $json = $this->getJson('/api/analytics/traffic-sources?from=2026-02-10&to=2026-02-11')->assertOk()->json();

        $this->assertSame(['from' => '2026-02-08', 'to' => '2026-02-09'], $json['previous_period']);
        $now = array_map(fn ($m) => $m['current'], $json['totals']);
        $this->assertEquals(['visits' => 100, 'orders' => 3, 'paids' => 2, 'conversion' => 2.0, 'average_check' => 2000, 'paid_sum' => 4000], $now);
        $this->assertEquals(100.0, $json['totals']['visits']['change']);
        $this->assertSame(1, $json['orders_without_source']);
        $this->assertNull($json['days_without_visits']);
        $this->assertSame(['organic', 'direct'], array_column($json['channels'], 'key'));
        $this->assertSame(['yandex', 'google'], array_column($json['channels'][0]['children'], 'name'));
        $this->assertSame([], $json['channels'][1]['children']);
        $this->assertSame(['2026-02-10', '2026-02-11'], $json['chart']['current']['labels']);
        $this->assertSame([90, 10], $json['chart']['current']['visits']);
        $this->assertSame([80, 20, 0, 0], array_column($json['devices'], 'visits'));

        $filtered = $this->getJson('/api/analytics/traffic-sources?from=2026-02-10&to=2026-02-11&channels[]=direct')->assertOk()->json();
        $this->assertEquals([10, 1], [$filtered['totals']['visits']['current'], $filtered['totals']['orders']['current']]);
    }

    public function test_days_without_tracking_are_empty_not_zero(): void
    {
        $this->history('2026-02-10', 'direct', null, 100);
        $this->order('2026-02-10 12:00:00', 'direct', null);
        $this->order('2026-02-11 12:00:00', 'direct', null);

        Sanctum::actingAs(User::factory()->create());
        $json = $this->getJson('/api/analytics/traffic-sources?from=2026-02-10&to=2026-02-11')->assertOk()->json();
        $this->assertSame([100, null], $json['chart']['current']['visits']);
        $this->assertEquals([1.0, null], $json['chart']['current']['conversion']);
        $this->assertEquals([100, 1.0, 2], [$json['totals']['visits']['current'], $json['totals']['conversion']['current'], $json['totals']['paids']['current']]);
        $this->assertNull($json['totals']['visits']['change']);
        $this->assertSame(['count' => 1, 'from' => '2026-02-11', 'to' => '2026-02-11'], $json['days_without_visits']);

        $empty = $this->getJson('/api/analytics/traffic-sources?from=2025-02-10&to=2025-02-11')->assertOk()->json();
        $this->assertNull($empty['totals']['visits']['current']);
        $this->assertNull($empty['totals']['conversion']['current']);
    }

    public function test_first_day_of_tracking_is_not_used_for_conversion(): void
    {
        $this->visit(['referrer' => 'https://ya.ru/']);
        $today = now()->toDateString();
        $this->order("{$today} 00:00:01", 'organic', 'yandex');
        Sanctum::actingAs(User::factory()->create());

        $totals = $this->getJson("/api/analytics/traffic-sources?from={$today}&to={$today}")->assertOk()->json('totals');
        $this->assertSame([1, 1, null], [$totals['visits']['current'], $totals['paids']['current'], $totals['conversion']['current']]);

        TrafficVisit::query()->update(['visited_at' => now()->subDay()]);
        $this->visit([]);
        $totals = $this->getJson("/api/analytics/traffic-sources?from={$today}&to={$today}")->json('totals');
        $this->assertEquals(100, $totals['conversion']['current']);
    }

    public function test_long_period_is_grouped_by_month_and_wrong_period_is_refused(): void
    {
        $this->history('2026-01-15', 'direct', null, 5);
        $this->history('2026-05-15', 'direct', null, 7);
        Sanctum::actingAs(User::factory()->create());

        $chart = $this->getJson('/api/analytics/traffic-sources?from=2026-01-01&to=2026-05-31')->assertOk()->json('chart.current');
        $this->assertSame(['2026-01', '2026-02', '2026-03', '2026-04', '2026-05'], $chart['labels']);
        $this->assertSame([5, 0, 0, 0, 7], $chart['visits']);

        $this->getJson('/api/analytics/traffic-sources?from=2026-02-11&to=2026-02-10')->assertUnprocessable();
        $this->getJson('/api/analytics/traffic-sources?from=1990-02-11&to=2026-02-10')->assertUnprocessable();
        $this->getJson('/api/analytics/traffic-sources?channels[]=bad')->assertUnprocessable();
    }

    public function test_details_join_own_visits_with_insales_history(): void
    {
        $today = now()->toDateString();
        $this->visit(['referrer' => 'https://ya.ru/']);
        $this->history($today, 'organic', 'yandex', 4, ['referrer_domain' => 'ya.ru']);
        $this->history($today, 'organic', 'yandex', 9, ['utm_source' => 'yandexsmartcamera', 'utm_medium' => 'organic']);
        $this->history($today, 'direct', null, 3);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/analytics/traffic-sources/details?channel=direct')->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create());
        $rows = $this->getJson("/api/analytics/traffic-sources/details?channel=organic&subchannel=yandex&from={$today}&to={$today}")->assertOk()->json('data');
        $this->assertSame([9, 5], array_column($rows, 'visits'));
        $this->assertSame('ya.ru', $rows[1]['referrer_domain']);
        $this->assertSame([3], array_column($this->getJson("/api/analytics/traffic-sources/details?channel=direct&from={$today}&to={$today}")->json('data'), 'visits'));
    }

    public function test_insales_history_is_imported_and_orders_keep_updated_at(): void
    {
        $visits = tempnam(sys_get_temp_dir(), 'ts');
        file_put_contents($visits, json_encode(['2026-02-10' => [
            'visits' => 7, 'devices' => ['mobile' => 5, 'desktop' => 2],
            'rows' => [['social:ig', '', 'ig', 'social', '', 3], ['social:instagram', 'l.instagram.com', '', '', '', 2], ['direct', '', '', '', '', 2]],
        ]]));
        $make = function (int $id, array $fields): void {
            DB::table('orders')->where('id', $id)->delete();
            DB::table('orders')->insert($fields + ['id' => $id, 'order_number' => (string) $id, 'status' => 'new', 'payment_status' => 'paid', 'total_amount' => 1, 'created_at' => '2026-02-10 10:30:15', 'updated_at' => '2026-02-11 00:00:00']);
        };
        $make(901, ['referrer_last' => 'https://yandex.ru/', 'landing_last' => 'https://again8.ru/']);
        $make(902, ['utm_source' => 'Instagram', 'landing_last' => 'https://again8.ru/?x=1']);
        $make(903, []);
        $make(904, ['landing_last' => 'https://again8.ru/?utm_source=tg&utm_medium=gogaladze']);
        $make(905, ['landing_last' => 'https://again8.ru/']);
        $make(40000, ['referrer_last' => 'https://yandex.ru/', 'landing_last' => 'https://again8.ru/']);
        $orders = tempnam(sys_get_temp_dir(), 'ts');
        file_put_contents($orders, "901;2026-02-10 10:30;Органический поиск (SEO) / yandex\n904;2020-01-01 00:00;Реклама / tg\n905;2026-02-10 17:30;Прямой трафик / Прочее\n");

        $this->artisan('traffic:import-insales', ['--visits' => $visits, '--orders' => $orders])->assertSuccessful();
        $this->assertSame(0, DB::table('traffic_daily_visits')->count());
        $this->assertNull(DB::table('orders')->where('id', 901)->value('traffic_channel'));

        foreach ([1, 2] as $run) {
            $this->artisan('traffic:import-insales', ['--visits' => $visits, '--orders' => $orders, '--apply' => true])->assertSuccessful();
        }
        $this->assertSame(7, (int) DB::table('traffic_daily_visits')->sum('visits'));
        $this->assertSame(5, (int) DB::table('traffic_daily_visits')->where('subchannel', 'instagram')->sum('visits'));
        $get = fn (int $id) => array_values((array) DB::table('orders')->where('id', $id)->first(['traffic_channel', 'traffic_subchannel', 'referrer_domain', 'updated_at']));
        $this->assertSame(['organic', 'yandex', 'yandex.ru', '2026-02-11 00:00:00'], $get(901));
        $this->assertSame(['social', 'instagram', null, '2026-02-11 00:00:00'], $get(902));
        $this->assertNull($get(903)[0]);
        $this->assertNull($get(904)[0], 'дата в выгрузке другая — это не тот заказ');
        $this->assertSame(['direct', null], array_slice($get(905), 0, 2));
        $this->assertNull($get(40000)[0], 'InSales не определил источник — оставляем пустым');
    }
}
