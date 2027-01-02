<?php

namespace App\Services\Traffic;

use App\Enums\TrafficChannel;
use App\Models\TrafficVisit;
use App\Models\UtmLink;

class TrafficVisitService
{
    public const COOKIE = 'visitor_id';

    public function __construct(private readonly TrafficSourceClassifier $classifier) {}

    /** Записывает визит; null — переход не считается визитом (возврат с оплаты, робот). */
    public function record(string $visitorId, array $input, ?string $userAgent): ?TrafficVisit
    {
        if ($this->isBot($userAgent) || $this->classifier->isServiceReferrer($input['referrer'] ?? null)) {
            return null;
        }

        $source = $this->classifier->classify($input);

        return TrafficVisit::create([
            ...$source,
            'channel' => $source['channel']->value,
            'visitor_id' => $visitorId,
            'device' => $this->device((string) $userAgent),
            'visited_at' => now(),
        ]);
    }

    /**
     * Поля источника для заказа: последний непрямой визит за окно атрибуции, как в InSales.
     * Прямой заход не затирает рекламу или поиск, с которых покупатель пришёл раньше.
     */
    public function orderAttributes(?string $visitorId, ?int $utmLinkId): array
    {
        $visit = null;
        if ($this->isVisitorId($visitorId)) {
            $visits = TrafficVisit::query()
                ->where('visitor_id', $visitorId)
                ->where('visited_at', '>=', now()->subMinutes((int) config('utm.attribution.cookie_minutes')))
                ->orderByDesc('id');
            $visit = (clone $visits)->where('channel', '!=', TrafficChannel::DIRECT->value)->first() ?? $visits->first();
        }

        if ($utmLinkId && (! $visit || $visit->channel === TrafficChannel::DIRECT->value)) {
            return $this->fromLink($utmLinkId);
        }
        if (! $visit) {
            return [];
        }

        // Метки из ссылки раздела «Источники заказов» главнее: их заказ получает отдельно.
        $utm = $utmLinkId ? [] : array_filter($visit->only(['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term']));

        return [
            'traffic_channel' => $visit->channel,
            'traffic_subchannel' => $visit->subchannel,
            'referrer_domain' => $visit->referrer_domain,
            ...$utm,
        ];
    }

    public function fromLink(int $utmLinkId): array
    {
        $utm = UtmLink::withTrashed()->find($utmLinkId)?->orderUtmAttributes();
        if (! $utm) {
            return [];
        }
        $source = $this->classifier->classify($utm);

        return ['traffic_channel' => $source['channel']->value, 'traffic_subchannel' => $source['subchannel'], 'referrer_domain' => null];
    }

    public function isVisitorId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{32}$/', $value) === 1;
    }

    private function isBot(?string $userAgent): bool
    {
        return ! $userAgent
            || preg_match('/bot|crawl|spider|slurp|preview|headless|lighthouse|pagespeed|monitor|curl|wget|python|phantom|selenium/i', $userAgent) === 1;
    }

    private function device(string $userAgent): string
    {
        return match (true) {
            (bool) preg_match('/iPad|Tablet|PlayBook|Silk|Android(?!.*Mobile)/i', $userAgent) => 'tablet',
            (bool) preg_match('/Mobi|iPhone|iPod|Android/i', $userAgent) => 'mobile',
            (bool) preg_match('/Windows|Macintosh|Linux|CrOS|X11/i', $userAgent) => 'desktop',
            default => 'other',
        };
    }
}
