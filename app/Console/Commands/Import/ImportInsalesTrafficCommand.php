<?php

namespace App\Console\Commands\Import;

use App\Enums\TrafficChannel;
use App\Services\Traffic\TrafficSourceClassifier;
use App\Services\Traffic\TrafficVisitService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Разовый перенос источников посещений из InSales: дневная история визитов и каналы старых заказов.
 *
 * Заказы обновляются прямо в таблице, без событий модели: иначе каждый ушёл бы в МойСклад.
 */
class ImportInsalesTrafficCommand extends Command
{
    protected $signature = 'traffic:import-insales
        {--visits= : JSON с визитами по дням из раздела «Источники посещений»}
        {--orders= : CSV «номер;дата создания;Источник посещений» из выгрузки заказов}
        {--apply : Записать; без ключа только показать, что изменится}';

    protected $description = 'Перенести источники посещений из InSales: визиты по дням и каналы старых заказов';

    /** Последний номер заказа, пришедший из InSales. */
    private const LAST_INSALES_ORDER = 40225;

    /** С 05.02.2026 InSales сам ставил источник каждому заказу: пусто там — источник неизвестен, не додумываем. */
    private const FIRST_LABELLED_ORDER = 31771;

    /** Прежняя колонка «Источник при последнем заходе» (лежит в orders.utm_source). */
    private const OLD_LABELS = [
        'Прямой трафик' => ['direct', null], 'Instagram' => ['social', 'instagram'], 'Яндекс' => ['organic', 'yandex'],
        'Google' => ['organic', 'google'], 'В контакте' => ['social', 'vk'], 'Почта' => ['email', null], 'Youtube' => ['social', 'youtube'],
        'Facebook' => ['social', 'facebook'], 'Яндекс.Директ' => ['adv', 'yandex'], 'Rambler' => ['organic', 'rambler'], 'Сайты' => ['redirect', null],
    ];

    public function handle(TrafficSourceClassifier $classifier, TrafficVisitService $visits): int
    {
        $apply = (bool) $this->option('apply');
        if ($path = $this->option('visits')) {
            $this->importVisits($path, $apply);
        }
        if ($path = $this->option('orders')) {
            $this->importOrders($path, $classifier, $visits, $apply);
        }
        $this->info($apply ? 'Записано.' : 'Проверка без записи. Для записи добавьте --apply.');

        return self::SUCCESS;
    }

    private function importVisits(string $path, bool $apply): void
    {
        $rows = $devices = [];
        foreach (json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR) as $date => $day) {
            $sum = 0;
            foreach ($day['rows'] as [$key, $domain, $source, $medium, $campaign, $count]) {
                [$channel, $subchannel] = array_pad(explode(':', $key, 2), 2, null);
                $rows[] = [
                    'date' => $date,
                    'channel' => TrafficChannel::from($channel)->value,
                    'subchannel' => $this->subchannel($subchannel),
                    'referrer_domain' => $domain ?: null,
                    'utm_source' => $source ?: null,
                    'utm_medium' => $medium ?: null,
                    'utm_campaign' => $campaign ?: null,
                    'visits' => $count,
                ];
                $sum += $count;
            }
            // Устройства InSales начал записывать 25.02.2026: раньше их нет, в тот день — неполный набор.
            if ($sum !== $day['visits'] || array_sum($day['devices']) > $day['visits']) {
                throw new \RuntimeException("Визиты за {$date} не сходятся с итогом дня.");
            }
            foreach (array_filter($day['devices']) as $device => $count) {
                $devices[] = ['date' => $date, 'device' => $device, 'visits' => $count];
            }
        }
        $this->line('Визиты: дней '.count(array_unique(array_column($rows, 'date'))).', строк '.count($rows).', визитов '.array_sum(array_column($rows, 'visits')));

        if ($apply) {
            DB::transaction(function () use ($rows, $devices) {
                DB::table('traffic_daily_visits')->delete();
                DB::table('traffic_daily_devices')->delete();
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('traffic_daily_visits')->insert($chunk);
                }
                foreach (array_chunk($devices, 500) as $chunk) {
                    DB::table('traffic_daily_devices')->insert($chunk);
                }
            });
        }
    }

    private function importOrders(string $path, TrafficSourceClassifier $classifier, TrafficVisitService $visits, bool $apply): void
    {
        $labels = [];
        foreach (array_filter(array_map('trim', file($path))) as $line) {
            [$id, $createdAt, $label] = str_getcsv($line, ';', '"', '');
            $labels[(int) $id] = [$createdAt, $label];
        }

        $groups = [];
        $stats = ['по данным InSales' => 0, 'по сохранённому переходу' => 0, 'по UTM-ссылке' => 0, 'источник неизвестен' => 0, 'дата не совпала' => 0];
        $checked = $same = 0;
        DB::table('orders')->whereNull('traffic_channel')
            ->select(['id', 'created_at', 'utm_source', 'utm_link_id', 'referrer_last', 'landing_last'])
            ->chunkById(2000, function ($orders) use ($labels, $classifier, $visits, &$groups, &$stats, &$checked, &$same) {
                foreach ($orders as $order) {
                    $known = $labels[$order->id] ?? null;
                    // Сверяем с точностью до суток: у заказов до апреля 2026 время в базе сдвинуто на 7 часов.
                    if ($known && abs(strtotime((string) $order->created_at) - strtotime($known[0])) > 86400) {
                        $stats['дата не совпала']++;

                        continue;
                    }
                    $derived = $order->id <= self::LAST_INSALES_ORDER ? $this->derive($order, $classifier) : null;
                    $domain = $derived['domain'] ?? null;

                    if ($known) {
                        $source = $this->fromInsalesLabel($known[1]);
                        $reason = 'по данным InSales';
                        $checked++;
                        $same += $derived && [$derived['channel'], $derived['subchannel']] === $source ? 1 : 0;
                    } elseif ($derived && $order->id < self::FIRST_LABELLED_ORDER) {
                        $source = [$derived['channel'], $derived['subchannel']];
                        $reason = 'по сохранённому переходу';
                    } elseif ($order->utm_link_id && $link = $visits->fromLink((int) $order->utm_link_id)) {
                        $source = [$link['traffic_channel'], $link['traffic_subchannel']];
                        $reason = 'по UTM-ссылке';
                    } else {
                        $stats['источник неизвестен']++;

                        continue;
                    }
                    $stats[$reason]++;
                    $groups[json_encode([...$source, $domain], JSON_UNESCAPED_UNICODE)][] = $order->id;
                }
            });

        foreach ($stats as $name => $count) {
            $this->line("Заказы, {$name}: {$count}");
        }
        $this->line("Сверка правил с InSales: совпало {$same} из {$checked}");

        if ($apply) {
            DB::transaction(function () use ($groups) {
                foreach ($groups as $key => $ids) {
                    [$channel, $subchannel, $domain] = json_decode($key, true);
                    foreach (array_chunk($ids, 1000) as $chunk) {
                        DB::table('orders')->whereIn('id', $chunk)->update([
                            'traffic_channel' => $channel, 'traffic_subchannel' => $subchannel, 'referrer_domain' => $domain,
                        ]);
                    }
                }
            });
        }
    }

    /** «Органический поиск (SEO) / yandex» → канал и подканал. */
    private function fromInsalesLabel(string $label): array
    {
        [$channel, $subchannel] = array_pad(explode(' / ', $label, 2), 2, null);
        $channel = TrafficChannel::fromLabel(str_replace('Прямой трафик / Прочее', 'Прямой трафик', $channel))
            ?? throw new \RuntimeException("Неизвестный канал InSales: {$label}");

        return [$channel->value, $subchannel === 'Прочее' ? null : $this->subchannel($subchannel)];
    }

    /** Канал по сохранённым в заказе рефереру, меткам входа и прежнему названию источника. */
    private function derive(object $order, TrafficSourceClassifier $classifier): ?array
    {
        $source = $classifier->classify(['referrer' => $order->referrer_last, ...$classifier->utmFromUrl($order->landing_last)]);
        $result = ['channel' => $source['channel']->value, 'subchannel' => $source['subchannel'], 'domain' => $source['referrer_domain']];
        if ($source['channel'] !== TrafficChannel::DIRECT) {
            return $result;
        }

        if ($old = self::OLD_LABELS[$order->utm_source] ?? null) {
            return ['channel' => $old[0], 'subchannel' => $old[1], 'domain' => $source['referrer_domain']];
        }

        // Ни источника, ни страницы входа — заказ завёл менеджер.
        return $order->landing_last ? $result : null;
    }

    /** InSales одно и то же пишет как «ig» и «instagram». */
    private function subchannel(?string $name): ?string
    {
        return $name === 'ig' ? 'instagram' : ($name ?: null);
    }
}
