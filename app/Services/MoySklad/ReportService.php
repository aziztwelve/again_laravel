<?php

namespace App\Services\MoySklad;

use App\Enums\OrderStatus;
use App\Models\DeliveryServiceSetting;
use App\Models\Order;
use Carbon\Carbon;
use Evgeek\Moysklad\MoySklad;
use Exception;
use Http;
use Illuminate\Http\Request;

class ReportService
{

    private MoySklad $moySklad;
    private $token;
    private $baseURL = "https://api.moysklad.ru/api/remap/1.2";

    public function __construct()
    {
        $moyskadSettings = DeliveryServiceSetting
            ::where('service_name', 'moysklad')
            ->first();

        if (!$moyskadSettings) {
            throw new Exception("Настройки для МойСклад не найдены. Пожалуйста, настройте сервис в админке.");
        }

        $this->token = $moyskadSettings->token;
        $this->moySklad = new MoySklad(["{$moyskadSettings->token}"]);
    }


    /**
     * Период отчёта: не раньше начала учёта (config analytics.start_date), по умолчанию от него до сейчас.
     * Выбранный период целиком до начала учёта даёт пустой отчёт (from = to).
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function reportPeriod(Request $request): array
    {
        $start = Carbon::parse((string) config('analytics.start_date'));

        $from = $request->get('from') ? Carbon::parse($request->get('from')) : $start->copy();
        $to = $request->get('to') ? Carbon::parse($request->get('to')) : now();

        if ($from->lt($start)) {
            $from = $start->copy();
        }
        if ($to->lt($from)) {
            $to = $from->copy();
        }

        return [$from, $to];
    }

    /**
     * МойСклад отдаёт суммы в копейках: в отчётах для людей нужны рубли.
     */
    private function rubles(mixed $kopecks): float
    {
        return round(((float) $kopecks) / 100, 2);
    }

    /**
     * Шаг графика по длине периода: сутки — по часам, до трёх месяцев — по дням, дальше — по месяцам.
     */
    private function plotInterval(Request $request, Carbon $from, Carbon $to): string
    {
        if (in_array($request->get('interval'), ['hour', 'day', 'month'], true)) {
            return $request->get('interval');
        }

        $days = $from->diffInDays($to);

        return match (true) {
            $days <= 1 => 'hour',
            $days <= 93 => 'day',
            default => 'month',
        };
    }

    public function report_dashboard($type)
    {

        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . $this->token,
            'Accept-Encoding' => 'gzip',
            'Content-Type' => 'application/json',
        ])->get("{$this->baseURL}/report/dashboard/" . $type);


        if (!$response->successful()) {
            return response()->json([
                'success' => false,
                'message' => json_decode($response->body())
            ], $response->getStatusCode());
        }

        return json_decode($response->body());
    }

    public function income_by_products(Request $request)
    {
        try {
            [$periodFrom, $periodTo] = $this->reportPeriod($request);
            $limit = 1000;
            $offset = 0;
            // $allProductsProfit = [];

            $totalProfit = 0;
            $totalRevenue = 0; // sellSum
            $totalCost = 0;    // sellCostSum

            do {
                $response = Http::withHeaders([
                    'Authorization' => 'Bearer ' . $this->token,
                    'Accept-Encoding' => 'gzip',
                    'Content-Type' => 'application/json',
                ])->get("{$this->baseURL}/report/profit/byproduct", [
                            'momentFrom' => $periodFrom->format('Y-m-d H:i:s'),
                            'momentTo' => $periodTo->format('Y-m-d H:i:s'),
                            'limit' => $limit,
                            'offset' => $offset,
                        ]);

                $data = $response->json();

                if (!isset($data['rows'])) {
                    break;
                }

                foreach ($data['rows'] as $item) {
                    $totalProfit += (float) ($item['profit'] ?? 0);
                    $totalRevenue += (float) ($item['sellSum'] ?? 0);
                    $totalCost += (float) ($item['sellCostSum'] ?? 0);

                }

                $received = count($data['rows']);
                $offset += $limit;

            } while ($received === $limit);


            return [
                'total_profit' => $this->rubles($totalProfit),
                'total_revenue' => $this->rubles($totalRevenue),
                'total_cost' => $this->rubles($totalCost),
            ];
        } catch (Exception $e) {
            return [
                'line' => $e->getLine(),
                "message" => $e->getMessage(),
                'stack_trace' => $e->getTraceAsString()
            ];
        }
    }


    public function financialSummarySales(Request $request)
    {
        [$dateFrom, $dateTo] = $this->reportPeriod($request);
        $interval = $this->plotInterval($request, $dateFrom, $dateTo);

        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . $this->token,
            'Accept-Encoding' => 'gzip',
            'Content-Type' => 'application/json',
        ])->get('https://api.moysklad.ru/api/remap/1.2/report/sales/plotseries', [
                    'momentFrom' => $dateFrom->format('Y-m-d H:i:s'),
                    'momentTo' => $dateTo->format('Y-m-d H:i:s'),
                    'interval' => $interval,
                ]);

        $data = $response->json();

        // Calculate totals from series
        $totalQuantity = 0;
        $totalSum = 0;
        $series = [];

        foreach ($data['series'] ?? [] as $item) {
            $totalQuantity += $item['quantity'];
            $totalSum += $item['sum'];

            $series[] = [
                // По часам подпись с временем, иначе все точки дня подписаны одной датой
                'date' => Carbon::parse($item['date'])->format($interval === 'hour' ? 'Y-m-d H:i' : 'Y-m-d'),
                'quantity' => $item['quantity'],
                'sum' => $this->rubles($item['sum']),
            ];
        }

        // МойСклад отдаёт точки не по порядку: график должен идти по датам
        usort($series, fn ($a, $b) => strcmp($a['date'], $b['date']));

        return [
            'total_quantity' => $totalQuantity,
            'total_sum' => $this->rubles($totalSum),
            'series' => $series,
        ];
    }

    /**
     * Сводка заказов из базы магазина, без отменённых. МойСклад считает все заказы подряд (с отменёнными)
     * и такой отчёт не фильтрует по состоянию. Количество заказов с запуска у базы и МойСклад совпадает.
     */
    public function financialSummaryOrders(Request $request)
    {
        [$dateFrom, $dateTo] = $this->reportPeriod($request);
        $interval = $this->plotInterval($request, $dateFrom, $dateTo);

        $bucketFormat = match ($interval) {
            'hour' => '%Y-%m-%d %H:00:00',
            'month' => '%Y-%m-01',
            default => '%Y-%m-%d',
        };

        $rows = Order::query()
            ->whereBetween('created_at', [$dateFrom, $dateTo])
            ->where('status', '!=', OrderStatus::CANCELLED->value)
            ->selectRaw('DATE_FORMAT(created_at, ?) as bucket, COUNT(*) as quantity, SUM(total_amount) as total', [$bucketFormat])
            ->groupBy('bucket')
            ->get()
            ->keyBy('bucket');

        // Точки без заказов тоже нужны: иначе на графике пропадают пустые часы и дни.
        $cursor = match ($interval) {
            'hour' => $dateFrom->copy()->startOfHour(),
            'month' => $dateFrom->copy()->startOfMonth(),
            default => $dateFrom->copy()->startOfDay(),
        };
        $keyFormat = match ($interval) {
            'hour' => 'Y-m-d H:00:00',
            'month' => 'Y-m-01',
            default => 'Y-m-d',
        };

        $totalQuantity = 0;
        $totalSum = 0.0;
        $series = [];

        while ($cursor->lte($dateTo)) {
            $row = $rows->get($cursor->format($keyFormat));
            $quantity = (int) ($row->quantity ?? 0);
            $sum = round((float) ($row->total ?? 0), 2);

            $totalQuantity += $quantity;
            $totalSum += $sum;
            $series[] = [
                'date' => $cursor->format($interval === 'hour' ? 'Y-m-d H:i' : 'Y-m-d'),
                'quantity' => $quantity,
                'sum' => $sum,
            ];

            match ($interval) {
                'hour' => $cursor->addHour(),
                'month' => $cursor->addMonth(),
                default => $cursor->addDay(),
            };
        }

        return [
            'total_quantity' => $totalQuantity,
            'total_sum' => round($totalSum, 2),
            'series' => $series,
        ];
    }
}
