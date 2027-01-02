<?php

namespace App\Services\Traffic;

use App\Enums\TrafficChannel;

/**
 * Определяет канал и подканал перехода по сайту-источнику и UTM-меткам.
 *
 * Правила повторяют InSales (сверены на 8 159 заказах из выгрузки), кроме мест, где InSales ошибался:
 * away.vk.ru, threads и WhatsApp он относил к «Переходам с сайтов», приложения Google и Telegram — к прямым заходам,
 * письма Unisender — к рекламе.
 */
class TrafficSourceClassifier
{
    private const UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];

    /** Возврат с оплаты или входа через другой сервис — это не источник. */
    private const SERVICE_HOSTS = [
        'robokassa.ru', 'robokassa.com', 'robokassa.kz', 'cloudpayments.ru', 'pay.yandex.ru', 'podeli.ru', 'qr.nspk.ru', 'tinkoff.ru',
        'tbank.ru', 'tcsbank.ru', 'sberbank.ru', 'sber.ru', 'passport.yandex.ru', 'oauth.yandex.ru', 'id.vk.com', 'id.vk.ru',
        'accounts.google.com', 'oauth.telegram.org',
    ];

    private const EMAIL_HOSTS = [
        'e.mail.ru' => 'mailru_mail', 'postmaster.mail.ru' => 'mailru_mail', 'mail.yandex.ru' => 'yandex_mail', 'mail.yandex.com' => 'yandex_mail',
        'mail.google.com' => 'gmail', 'com.google.android.gm' => 'gmail', 'mail.rambler.ru' => 'rambler_mail', 'outlook.live.com' => 'outlook',
    ];

    private const MESSENGER_HOSTS = [
        'web.telegram.org' => 'telegram', 't.me' => 'telegram', 'org.telegram.messenger' => 'telegram', 'max.ru' => 'max', 'wa.me' => 'whatsapp',
        'l.wl.co' => 'whatsapp', 'whatsapp.com' => 'whatsapp', 'viber.com' => 'viber',
    ];

    private const AI_HOSTS = [
        'chatgpt.com' => 'chatgpt', 'chat.openai.com' => 'chatgpt', 'perplexity.ai' => 'perplexity', 'gemini.google.com' => 'gemini',
        'copilot.microsoft.com' => 'copilot', 'claude.ai' => 'claude', 'deepseek.com' => 'deepseek', 'giga.chat' => 'gigachat',
    ];

    private const SOCIAL_HOSTS = [
        'instagram.com' => 'instagram', 'facebook.com' => 'facebook', 'vk.com' => 'vk', 'vk.ru' => 'vk', 'vkvideo.ru' => 'vk', 'ok.ru' => 'ok',
        'youtube.com' => 'youtube', 'youtu.be' => 'youtube', 'tiktok.com' => 'tiktok', 'pinterest.com' => 'pinterest', 'pinterest.ru' => 'pinterest',
        'dzen.ru' => 'dzen', 'threads.com' => 'threads', 'threads.net' => 'threads', 't.co' => 'twitter', 'x.com' => 'twitter', 'twitter.com' => 'twitter',
    ];

    /** Разные написания одного источника в метках. */
    private const SOURCE_ALIASES = [
        'ig' => 'instagram', 'insta' => 'instagram', 'inst' => 'instagram', 'fb' => 'facebook', 'pint' => 'pinterest', 'telegram' => 'tg',
        'vkontakte' => 'vk', 'yt' => 'youtube',
    ];

    private const AD_MEDIUMS = ['cpc', 'ppc', 'cpm', 'cpa', 'cpv', 'ads', 'ad', 'paid', 'banner', 'target', 'retargeting', 'display'];

    private const SOCIAL_MEDIUMS = ['social', 'smm', 'social_media', 'social-media', 'social-network'];

    private const EMAIL_MEDIUMS = ['email', 'e-mail', 'mail', 'newsletter'];

    /**
     * @param  array{referrer?: ?string, utm_source?: ?string, utm_medium?: ?string, utm_campaign?: ?string, utm_content?: ?string, utm_term?: ?string, click?: ?string}  $input
     * @return array{channel: TrafficChannel, subchannel: ?string, referrer_domain: ?string, utm_source: ?string, utm_medium: ?string, utm_campaign: ?string, utm_content: ?string, utm_term: ?string}
     */
    public function classify(array $input): array
    {
        $domain = $this->externalDomain($input['referrer'] ?? null);
        $utm = [];
        foreach (self::UTM_KEYS as $key) {
            $utm[$key] = $this->clean($input[$key] ?? null);
        }

        [$channel, $subchannel] = $this->byUtm($utm, $domain)
            ?? $this->byClickId($input['click'] ?? null)
            ?? $this->byDomain($domain);

        return [
            'channel' => $channel,
            'subchannel' => $subchannel === null ? null : mb_substr($subchannel, 0, 100),
            'referrer_domain' => $domain,
            ...$utm,
        ];
    }

    /** Страница оплаты или входа: такой переход не начинает новый визит. */
    public function isServiceReferrer(?string $referrer): bool
    {
        $host = $this->host($referrer);

        return $host !== null && $this->matches($host, self::SERVICE_HOSTS);
    }

    /** UTM-метки из адреса страницы входа. */
    public function utmFromUrl(?string $url): array
    {
        parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);

        return array_map(fn ($value) => $this->clean(is_string($value) ? $value : null), array_intersect_key($query, array_flip(self::UTM_KEYS)));
    }

    private function byUtm(array $utm, ?string $domain): ?array
    {
        $source = mb_strtolower((string) $utm['utm_source']);
        $medium = mb_strtolower((string) $utm['utm_medium']);
        if ($source === '' && $medium === '') {
            return null;
        }
        $source = self::SOURCE_ALIASES[$source] ?? $source;

        if (in_array($medium, self::AD_MEDIUMS, true)) {
            return [TrafficChannel::ADS, $source ?: null];
        }
        if (in_array($medium, self::EMAIL_MEDIUMS, true) || in_array($source, ['email', 'unisender'], true)) {
            return [TrafficChannel::EMAIL, $utm['utm_source'] ?: 'email'];
        }
        if ($medium === 'organic') {
            return [TrafficChannel::ORGANIC, $source ?: null];
        }
        if (in_array($medium, self::SOCIAL_MEDIUMS, true) || in_array($source, self::SOCIAL_HOSTS, true)) {
            return [TrafficChannel::SOCIAL, $source ?: ($domain ? $this->byDomain($domain)[1] : null)];
        }
        if (in_array($source, ['tg', 'yandex', 'google'], true)) {
            return [TrafficChannel::ADS, $source];
        }
        if (in_array($source, ['max', 'whatsapp', 'viber'], true)) {
            return [TrafficChannel::MESSENGER, $source];
        }
        if ($ai = $this->matches($source, array_keys(self::AI_HOSTS))) {
            return [TrafficChannel::AI, self::AI_HOSTS[$ai]];
        }

        // Незнакомая метка: есть сайт-источник — переход с сайта, нет — «Прочее».
        return $domain && $source !== '' ? [TrafficChannel::REDIRECT, $source] : [TrafficChannel::OTHER, null];
    }

    private function byClickId(?string $click): ?array
    {
        return match ($click) {
            'yclid' => [TrafficChannel::ADS, 'yandex'],
            'gclid' => [TrafficChannel::ADS, 'google'],
            default => null,
        };
    }

    private function byDomain(?string $domain): array
    {
        if ($domain === null) {
            return [TrafficChannel::DIRECT, null];
        }
        foreach ([
            [TrafficChannel::EMAIL, self::EMAIL_HOSTS],
            [TrafficChannel::MESSENGER, self::MESSENGER_HOSTS],
            [TrafficChannel::AI, self::AI_HOSTS],
            [TrafficChannel::SOCIAL, self::SOCIAL_HOSTS],
        ] as [$channel, $hosts]) {
            if ($host = $this->matches($domain, array_keys($hosts))) {
                return [$channel, $hosts[$host]];
            }
        }
        if ($engine = $this->searchEngine($domain)) {
            return [TrafficChannel::ORGANIC, $engine];
        }

        return [TrafficChannel::REDIRECT, $domain];
    }

    private function searchEngine(string $domain): ?string
    {
        $host = preg_replace('/^(www|m|search|[a-z]{2}\.search|[a-z]{2})\./', '', $domain);
        if ($domain === 'com.google.android.googlequicksearchbox') {
            return 'google';
        }

        return match (true) {
            $this->matches($domain, ['ya.ru']) !== null, (bool) preg_match('/^yandex\.(com\.)?[a-z]{2,3}$/', $host) => 'yandex',
            (bool) preg_match('/^google\.(com?\.)?[a-z]{2,3}$/', $host) => 'google',
            (bool) preg_match('/(^|\.)yahoo\.com$/', $domain) => 'yahoo',
            $host === 'bing.com' => 'bing',
            $host === 'duckduckgo.com' => 'duckduckgo',
            in_array($host, ['rambler.ru', 'nova.rambler.ru'], true) => 'rambler',
            $domain === 'go.mail.ru' => 'mailru',
            $domain === 'search.brave.com' => 'brave',
            $host === 'ecosia.org' => 'ecosia',
            $host === 'baidu.com' => 'baidu',
            default => null,
        };
    }

    /** Домен источника; свой сайт и служебные страницы источником не считаются. */
    private function externalDomain(?string $referrer): ?string
    {
        $host = $this->host($referrer);
        if ($host === null || $this->matches($host, self::SERVICE_HOSTS) || $this->matches($host, $this->ownHosts())) {
            return null;
        }

        return mb_substr($host, 0, 190);
    }

    private function ownHosts(): array
    {
        return array_filter([parse_url((string) config('app.url'), PHP_URL_HOST), ...(array) config('app.legacy_hosts')]);
    }

    private function host(?string $referrer): ?string
    {
        $host = parse_url(trim((string) $referrer), PHP_URL_HOST);
        $host = is_string($host) ? mb_strtolower($host) : '';

        // android-app://org.telegram.messenger тоже разбирается как хост.
        return preg_match('/^[\p{L}\p{N}._-]+$/u', $host) ? $host : null;
    }

    /** Совпадение с хостом из списка или его поддоменом. */
    private function matches(string $host, array $list): ?string
    {
        foreach ($list as $item) {
            if ($host === $item || str_ends_with($host, '.'.$item)) {
                return $item;
            }
        }

        return null;
    }

    private function clean(?string $value): ?string
    {
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub((string) $value)));

        return $value === '' ? null : mb_substr($value, 0, 190);
    }
}
