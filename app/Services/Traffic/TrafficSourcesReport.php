<?php

namespace App\Services\Traffic;

use App\Enums\PaymentStatus;
use App\Enums\TrafficChannel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Отчёт «Источники посещений» — показатели и формулы как в одноимённом разделе InSales:
 * заказы — все с известным источником (и неоплаченные), оплаты — оплаченные, конверсия — оплаты / визиты.
 *
 * Визиты складываются из своего учёта (traffic_visits) и истории InSales (traffic_daily_visits). За дни,
 * когда визиты не записывались, отдаём null, а не ноль. В конверсию такие и неполные дни (когда учёт начался
 * или закончился среди дня) не берём.
 */
class TrafficSourcesReport
{
    /** Длиннее — график по месяцам, а не по дням. */
    private const DAILY_CHART_DAYS = 93;

    /** День переезда с InSales: там визиты только до обеда, заказы — за весь день. */
    private const MOVING_DAY = '2026-11-04';

    private const METRICS = ['visits', 'orders', 'paids', 'conversion', 'average_check', 'paid_sum'];

    /** @param  string[]  $channels  пусто — все каналы */
    public function build(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $prevFrom, CarbonImmutable $prevTo, array $channels = []): array
    {
        $current = $this->collect($from, $to, $channels);
        $previous = $this->collect($prevFrom, $prevTo, $channels);

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'previous_period' => ['from' => $prevFrom->toDateString(), 'to' => $prevTo->toDateString()],
            'totals' => $this->compare($current, $previous),
            'chart' => [
                'current' => $this->chart($current, $from, $to),
                'previous' => $this->chart($previous, $prevFrom, $prevTo),
            ],
            'channels' => $this->channels($current, $previous),
            'devices' => $this->devices($from, $to, $prevFrom, $prevTo, $channels),
            'channel_options' => array_map(fn ($c) => ['key' => $c->value, 'name' => $c->label()], TrafficChannel::cases()),
            'days_without_visits' => $this->missingDays($current['days']),
            'orders_without_source' => $this->orders($from, $to)->whereNull('traffic_channel')->count(),
        ];
    }

    /** Домены и UTM-метки визитов одного канала или подканала. */
    public function details(CarbonImmutable $from, CarbonImmutable $to, string $channel, ?string $subchannel): Collection
    {
        $columns = ['referrer_domain', 'utm_source', 'utm_campaign', 'utm_medium'];
        $where = fn (Builder $q) => $q->where('channel', $channel)->where('subchannel', $subchannel);
        $own = $where($this->visits($from, $to))->select($columns)->selectRaw('COUNT(*) as visits')->groupBy($columns);
        $history = $where($this->history($from, $to))->select($columns)->selectRaw('SUM(visits) as visits')->groupBy($columns);

        return DB::query()->fromSub($own->unionAll($history), 'v')
            ->select($columns)->selectRaw('SUM(visits) as visits')
            ->groupBy($columns)->orderByDesc('visits')->limit(1000)->get()
            ->map(fn ($row) => [...(array) $row, 'visits' => (int) $row->visits]);
    }

    /** @return array{rows: Collection, days: array<string, string>} строки день × канал × подканал и учёт визитов по дням: '', partial, full */
    private function collect(CarbonImmutable $from, CarbonImmutable $to, array $channels): array
    {
        $paid = PaymentStatus::PAID->value;
        $visits = $this->visits($from, $to)->when($channels, fn ($q) => $q->whereIn('channel', $channels))
            ->selectRaw('DATE(visited_at) as day, channel, subchannel, COUNT(*) as visits, 0 as orders, 0 as paids, 0 as paid_sum')
            ->groupBy('day', 'channel', 'subchannel');
        $history = $this->history($from, $to)->when($channels, fn ($q) => $q->whereIn('channel', $channels))
            ->selectRaw('date as day, channel, subchannel, SUM(visits) as visits, 0 as orders, 0 as paids, 0 as paid_sum')
            ->groupBy('day', 'channel', 'subchannel');
        $orders = $this->orders($from, $to)->whereNotNull('traffic_channel')
            ->when($channels, fn ($q) => $q->whereIn('traffic_channel', $channels))
            ->selectRaw('DATE(created_at) as day, traffic_channel as channel, traffic_subchannel as subchannel, 0 as visits, COUNT(*) as orders')
            ->selectRaw('SUM(payment_status = ?) as paids, SUM(CASE WHEN payment_status = ? THEN total_amount ELSE 0 END) as paid_sum', [$paid, $paid])
            ->groupBy('day', 'channel', 'subchannel');

        $days = $this->trackedDays($from, $to);

        return [
            'days' => $days,
            'rows' => $visits->get()->concat($history->get())->concat($orders->get())->map(fn ($row) => [
                'day' => (string) $row->day,
                'channel' => $row->channel,
                'subchannel' => $row->subchannel,
                'visits' => (int) $row->visits,
                'orders' => (int) $row->orders,
                'paids' => (int) $row->paids,
                'paid_sum' => (float) $row->paid_sum,
                'full_day_visits' => ($days[(string) $row->day] ?? '') === 'full' ? (int) $row->visits : 0,
                'full_day_paids' => ($days[(string) $row->day] ?? '') === 'full' ? (int) $row->paids : 0,
            ]),
        ];
    }

    private function visits(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return DB::table('traffic_visits')->whereBetween('visited_at', [$from->startOfDay(), $to->endOfDay()]);
    }

    private function history(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return DB::table('traffic_daily_visits')->whereBetween('date', [$from->toDateString(), $to->toDateString()]);
    }

    private function orders(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return DB::table('orders')->whereNull('deleted_at')->whereBetween('created_at', [$from->startOfDay(), $to->endOfDay()]);
    }

    /** @return array<string, string> '' — визиты не записывались, partial — только часть дня, full — весь день */
    private function trackedDays(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $own = DB::table('traffic_visits')->min('visited_at');
        $own = $own ? substr((string) $own, 0, 10) : null;
        $history = DB::table('traffic_daily_visits')->selectRaw('MIN(date) as first, MAX(date) as last')->first();
        $today = now()->toDateString();

        $days = [];
        for ($day = $from->startOfDay(); $day <= $to; $day = $day->addDay()) {
            $date = $day->toDateString();
            $tracked = ($own && $date >= $own && $date <= $today)
                || ($history->first && $date >= $history->first && $date <= $history->last);
            $days[$date] = match (true) {
                ! $tracked => '',
                $date === $own, $date === self::MOVING_DAY => 'partial',
                default => 'full',
            };
        }

        return $days;
    }

    private function missingDays(array $days): ?array
    {
        $missing = array_keys(array_filter($days, fn ($tracked, $day) => ! $tracked && $day <= now()->toDateString(), ARRAY_FILTER_USE_BOTH));

        return $missing ? ['count' => count($missing), 'from' => $missing[0], 'to' => end($missing)] : null;
    }

    private function metrics(Collection $rows, array $days): array
    {
        $visits = array_filter($days) ? $rows->sum('visits') : null;
        $fullDayVisits = in_array('full', $days, true) ? $rows->sum('full_day_visits') : null;
        $paids = $rows->sum('paids');
        $sum = round($rows->sum('paid_sum'), 2);

        return [
            'visits' => $visits,
            'orders' => $rows->sum('orders'),
            'paids' => $paids,
            'conversion' => $fullDayVisits === null ? null : ($fullDayVisits > 0 ? round($rows->sum('full_day_paids') / $fullDayVisits * 100, 1) : 0.0),
            'average_check' => $paids > 0 ? round($sum / $paids, 2) : 0.0,
            'paid_sum' => $sum,
        ];
    }

    private function compare(array $current, array $previous, ?\Closure $filter = null): array
    {
        $now = $this->metrics($filter ? $current['rows']->filter($filter) : $current['rows'], $current['days']);
        $before = $this->metrics($filter ? $previous['rows']->filter($filter) : $previous['rows'], $previous['days']);
        // Неполный период с полным не сравниваем: получилось бы ложное падение визитов.
        $comparable = ! in_array('', $current['days'], true) && ! in_array('', $previous['days'], true);

        $result = [];
        foreach (self::METRICS as $metric) {
            $result[$metric] = [
                'current' => $now[$metric],
                'previous' => $before[$metric],
                'change' => $metric === 'visits' && ! $comparable ? null : $this->change($now[$metric], $before[$metric]),
            ];
        }

        return $result;
    }

    private function change(int|float|null $now, int|float|null $before): ?float
    {
        if ($now === null || $before === null) {
            return null;
        }
        if ((float) $before === 0.0) {
            return (float) $now === 0.0 ? 0.0 : 100.0;
        }

        return round(($now - $before) / $before * 100, 1);
    }

    private function channels(array $current, array $previous): array
    {
        $pairs = $current['rows']->concat($previous['rows'])->groupBy('channel')
            ->map(fn (Collection $rows) => $rows->pluck('subchannel')->unique()->values());
        $sort = fn (array $row) => [-(int) $row['visits']['current'], -$row['orders']['current'], $row['name']];

        return $pairs->map(function (Collection $subchannels, string $channel) use ($current, $previous, $sort) {
            $children = $subchannels->filter(fn ($name) => $name !== null)->isEmpty() ? [] : $subchannels->map(fn ($name) => [
                'key' => $name,
                'name' => $name ?? 'не указан',
                ...$this->compare($current, $previous, fn ($row) => $row['channel'] === $channel && $row['subchannel'] === $name),
            ])->sortBy($sort)->values()->all();

            return [
                'key' => $channel,
                'name' => TrafficChannel::tryFrom($channel)?->label() ?? $channel,
                ...$this->compare($current, $previous, fn ($row) => $row['channel'] === $channel),
                'children' => $children,
            ];
        })->sortBy($sort)->values()->all();
    }

    private function chart(array $data, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $length = $from->startOfDay()->diffInDays($to->endOfDay()) <= self::DAILY_CHART_DAYS ? 10 : 7;
        $rows = $data['rows']->groupBy(fn ($row) => substr($row['day'], 0, $length));

        $points = [];
        foreach ($data['days'] as $day => $tracked) {
            $points[substr($day, 0, $length)][$day] = $tracked;
        }

        $chart = ['labels' => [], 'visits' => [], 'orders' => [], 'paids' => [], 'conversion' => []];
        foreach ($points as $label => $days) {
            $metrics = $this->metrics($rows->get($label, collect()), $days);
            $chart['labels'][] = (string) $label;
            foreach (['visits', 'orders', 'paids', 'conversion'] as $metric) {
                $chart[$metric][] = $metrics[$metric];
            }
        }

        return $chart;
    }

    private function devices(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $prevFrom, CarbonImmutable $prevTo, array $channels): array
    {
        $count = function ($from, $to) use ($channels): array {
            $own = $this->visits($from, $to)->when($channels, fn ($q) => $q->whereIn('channel', $channels))
                ->selectRaw('device, COUNT(*) as n')->groupBy('device')->pluck('n', 'device')->all();
            // История InSales не делит устройства по каналам — с фильтром она не подходит.
            $history = $channels ? [] : DB::table('traffic_daily_devices')->whereBetween('date', [$from->toDateString(), $to->toDateString()])
                ->selectRaw('device, SUM(visits) as n')->groupBy('device')->pluck('n', 'device')->all();

            return ['own' => $own, 'history' => $history];
        };
        $now = $count($from, $to);
        $before = $count($prevFrom, $prevTo);
        $value = fn (array $data, string $key) => (int) ($data['own'][$key] ?? 0) + (int) ($data['history'][$key] ?? 0);

        return collect(['mobile' => 'Мобильный', 'desktop' => 'Десктоп', 'tablet' => 'Планшет', 'other' => 'Другое'])
            ->map(fn ($name, $key) => ['key' => $key, 'name' => $name, 'visits' => $value($now, $key), 'previous' => $value($before, $key)])
            ->values()->all();
    }
}
