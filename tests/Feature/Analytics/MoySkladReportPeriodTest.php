<?php

namespace Tests\Feature\Analytics;

use App\Models\DeliveryServiceSetting;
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

        (new ReportService())->financialSummaryOrders($this->request(['from' => '2026-01-01 00:00:00', 'to' => '2026-11-10 23:59:59']));

        $this->assertSame('2026-11-04 00:00:00', $this->sentParam('report/orders/plotseries', 'momentFrom'));
        $this->assertSame('2026-11-10 23:59:59', $this->sentParam('report/orders/plotseries', 'momentTo'));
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

        $orders = $service->financialSummaryOrders($this->request());
        $this->assertSame(5000.0, $orders['total_sum']);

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
            '*report/orders/plotseries*' => Http::response(['series' => [
                ['date' => '2026-11-10 00:00:00', 'quantity' => 1, 'sum' => 100],
                ['date' => '2026-11-05 00:00:00', 'quantity' => 1, 'sum' => 200],
            ]]),
        ]);
        $service = new ReportService();

        $this->assertSame(['2026-11-04', '2026-11-08', '2026-11-29'], array_column($service->financialSummarySales($this->request())['series'], 'date'));
        $this->assertSame(['2026-11-05', '2026-11-10'], array_column($service->financialSummaryOrders($this->request())['series'], 'date'));
    }

    public function test_income_report_uses_launch_date_when_no_period_given(): void
    {
        $this->fakeMoySklad();

        (new ReportService())->income_by_products($this->request());

        $this->assertSame('2026-11-04 00:00:00', $this->sentParam('report/profit/byproduct', 'momentFrom'));
    }
}
