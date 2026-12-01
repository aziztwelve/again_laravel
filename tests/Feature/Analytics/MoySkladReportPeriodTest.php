<?php

namespace Tests\Feature\Analytics;

use App\Models\DeliveryServiceSetting;
use App\Models\Order;
use App\Services\MoySklad\ReportService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * «Сводка» аналитики: данные только с запуска магазина (04.11.2026) и суммы в рублях,
 * а не в копейках, в которых их отдаёт МойСклад.
 */
class MoySkladReportPeriodTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        DeliveryServiceSetting::query()->updateOrCreate(
            ['service_name' => 'moysklad'],
            ['token' => 'test-token']
        );

        config(['analytics.start_date' => '2026-11-04 00:00:00']);
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(12, 0));
    }

    private function fakeMoySklad(): void
    {
        Http::fake([
            '*report/sales/plotseries*' => Http::response(['series' => [
                ['date' => '2026-11-04 00:00:00', 'quantity' => 2, 'sum' => 1000000],
                ['date' => '2026-11-05 00:00:00', 'quantity' => 1, 'sum' => 250050],
            ]]),
            '*report/orders/plotseries*' => Http::response(['series' => [
                ['date' => '2026-11-04 00:00:00', 'quantity' => 3, 'sum' => 500000],
            ]]),
            '*report/profit/byproduct*' => Http::response(['rows' => [
                ['profit' => 120000, 'sellSum' => 300000, 'sellCostSum' => 180000],
                ['profit' => 30050, 'sellSum' => 100050, 'sellCostSum' => 70000],
            ]]),
        ]);
    }

    private function request(array $query = []): Request
    {
        return Request::create('/x', 'GET', $query);
    }

    private function sentParam(string $urlPart, string $param): ?string
    {
        $found = null;
        Http::assertSent(function (HttpRequest $request) use ($urlPart, $param, &$found) {
            if (str_contains($request->url(), $urlPart)) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $found = $query[$param] ?? null;

                return true;
            }

            return false;
        });

        return $found;
    }

    public function test_without_period_report_starts_at_launch_date_and_ends_now(): void
    {
        $this->fakeMoySklad();

        (new ReportService())->financialSummarySales($this->request());

        $this->assertSame('2026-11-04 00:00:00', $this->sentParam('report/sales/plotseries', 'momentFrom'));
        $this->assertSame('2026-12-01 12:00:00', $this->sentParam('report/sales/plotseries', 'momentTo'));
        $this->assertSame('day', $this->sentParam('report/sales/plotseries', 'interval'));
    }

    public function test_period_before_launch_is_cut_to_launch_date(): void
    {
        $this->fakeMoySklad();

        (new ReportService())->financialSummarySales($this->request(['from' => '2026-01-01 00:00:00', 'to' => '2026-11-10 23:59:59']));

        $this->assertSame('2026-11-04 00:00:00', $this->sentParam('report/sales/plotseries', 'momentFrom'));
        $this->assertSame('2026-11-10 23:59:59', $this->sentParam('report/sales/plotseries', 'momentTo'));
    }

    public function test_period_after_launch_is_kept_as_chosen(): void
    {
        $this->fakeMoySklad();

        (new ReportService())->financialSummarySales($this->request(['from' => '2026-11-20 00:00:00', 'to' => '2026-11-20 23:59:59']));

        $this->assertSame('2026-11-20 00:00:00', $this->sentParam('report/sales/plotseries', 'momentFrom'));
        $this->assertSame('hour', $this->sentParam('report/sales/plotseries', 'interval'));
    }

    public function test_period_entirely_before_launch_is_empty(): void
    {
        $this->fakeMoySklad();

        (new ReportService())->financialSummarySales($this->request(['from' => '2026-10-01 00:00:00', 'to' => '2026-10-31 23:59:59']));

        $this->assertSame('2026-11-04 00:00:00', $this->sentParam('report/sales/plotseries', 'momentFrom'));
        $this->assertSame('2026-11-04 00:00:00', $this->sentParam('report/sales/plotseries', 'momentTo'));
    }

    public function test_sums_are_converted_from_kopecks_to_rubles(): void
    {
        $this->fakeMoySklad();
        $service = new ReportService();

        $sales = $service->financialSummarySales($this->request());
        $this->assertSame(3, $sales['total_quantity']);
        $this->assertSame(12500.5, $sales['total_sum']);
        $this->assertSame([10000.0, 2500.5], array_column($sales['series'], 'sum'));

        $income = $service->income_by_products($this->request());
        $this->assertSame(1500.5, $income['total_profit']);
        $this->assertSame(4000.5, $income['total_revenue']);
        $this->assertSame(2500.0, $income['total_cost']);
    }

    public function test_series_are_sorted_by_date(): void
    {
        Http::fake([
            '*report/sales/plotseries*' => Http::response(['series' => [
                ['date' => '2026-11-29 00:00:00', 'quantity' => 1, 'sum' => 100],
                ['date' => '2026-11-04 00:00:00', 'quantity' => 1, 'sum' => 200],
                ['date' => '2026-11-08 00:00:00', 'quantity' => 1, 'sum' => 300],
            ]]),
        ]);
        $service = new ReportService();

        $this->assertSame(['2026-11-04', '2026-11-08', '2026-11-29'], array_column($service->financialSummarySales($this->request())['series'], 'date'));
    }

    private function order(string $status, float $total, string $createdAt): Order
    {
        static $counter = 0;
        $counter++;

        $order = Order::create([
            'order_number' => 'REP-'.$counter,
            'client_id' => null,
            'status' => $status,
            'payment_status' => 'paid',
            'total_amount' => $total,
        ]);

        return tap($order, fn (Order $o) => $o->forceFill(['created_at' => $createdAt])->save());
    }

    public function test_orders_summary_does_not_count_cancelled_orders(): void
    {
        // Далёкий период: в тестовой базе его заказов нет.
        config(['analytics.start_date' => '2031-03-01 00:00:00']);
        $this->travelTo(now()->setDate(2031, 3, 10)->setTime(12, 0));

        $this->order('delivered', 1000, '2031-03-02 10:00:00');
        $this->order('new', 500.5, '2031-03-02 15:30:00');
        $this->order('cancelled', 9999, '2031-03-02 16:00:00');
        $this->order('processing', 250, '2031-03-04 09:00:00');
        $this->order('cancelled', 7777, '2031-03-04 09:30:00');
        $this->order('delivered', 4000, '2031-02-20 12:00:00');

        $orders = (new ReportService())->financialSummaryOrders($this->request());

        $this->assertSame(3, $orders['total_quantity']);
        $this->assertSame(1750.5, $orders['total_sum']);

        $byDate = array_column($orders['series'], null, 'date');
        $this->assertSame(2, $byDate['2031-03-02']['quantity']);
        $this->assertSame(1500.5, $byDate['2031-03-02']['sum']);
        $this->assertSame(1, $byDate['2031-03-04']['quantity']);
        $this->assertSame(0, $byDate['2031-03-03']['quantity']);
        $this->assertSame('2031-03-01', $orders['series'][0]['date']);
        $this->assertSame('2031-03-10', end($orders['series'])['date']);
    }

    public function test_orders_summary_ignores_orders_before_launch_and_respects_chosen_period(): void
    {
        config(['analytics.start_date' => '2031-03-01 00:00:00']);
        $this->travelTo(now()->setDate(2031, 3, 10)->setTime(12, 0));

        $this->order('delivered', 4000, '2031-02-28 23:59:00');
        $this->order('delivered', 100, '2031-03-05 10:00:00');
        $this->order('delivered', 200, '2031-03-06 23:59:30');
        $this->order('delivered', 300, '2031-03-07 00:00:00');

        $service = new ReportService();

        $chosen = $service->financialSummaryOrders($this->request(['from' => '2031-03-05 00:00:00', 'to' => '2031-03-06 23:59:59']));
        $this->assertSame(2, $chosen['total_quantity']);
        $this->assertSame(300.0, $chosen['total_sum']);

        $beforeLaunch = $service->financialSummaryOrders($this->request(['from' => '2031-01-01 00:00:00', 'to' => '2031-02-28 23:59:59']));
        $this->assertSame(0, $beforeLaunch['total_quantity']);
        $this->assertSame(0.0, $beforeLaunch['total_sum']);
    }

    public function test_orders_summary_by_hour_for_one_day(): void
    {
        config(['analytics.start_date' => '2031-03-01 00:00:00']);
        $this->travelTo(now()->setDate(2031, 3, 10)->setTime(12, 0));

        $this->order('delivered', 100, '2031-03-05 09:15:00');
        $this->order('cancelled', 900, '2031-03-05 09:40:00');
        $this->order('delivered', 50, '2031-03-05 11:00:00');

        $orders = (new ReportService())->financialSummaryOrders($this->request(['from' => '2031-03-05 00:00:00', 'to' => '2031-03-05 23:59:59']));
        $byDate = array_column($orders['series'], null, 'date');

        $this->assertSame(24, count($orders['series']));
        $this->assertSame(1, $byDate['2031-03-05 09:00']['quantity']);
        $this->assertSame(100.0, $byDate['2031-03-05 09:00']['sum']);
        $this->assertSame(1, $byDate['2031-03-05 11:00']['quantity']);
        $this->assertSame(0, $byDate['2031-03-05 10:00']['quantity']);
    }

    public function test_income_report_uses_launch_date_when_no_period_given(): void
    {
        $this->fakeMoySklad();

        (new ReportService())->income_by_products($this->request());

        $this->assertSame('2026-11-04 00:00:00', $this->sentParam('report/profit/byproduct', 'momentFrom'));
    }
}
