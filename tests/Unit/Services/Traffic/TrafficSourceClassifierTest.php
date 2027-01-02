<?php

namespace Tests\Unit\Services\Traffic;

use App\Services\Traffic\TrafficSourceClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TrafficSourceClassifierTest extends TestCase
{
    public static function sources(): array
    {
        return [
            'без источника' => [[], 'direct', null, null],
            'Яндекс, как на скриншоте' => [['referrer' => 'https://ya.ru/'], 'organic', 'yandex', 'ya.ru'],
            'Яндекс Казахстан' => [['referrer' => 'https://yandex.kz/search/?text=x'], 'organic', 'yandex', 'yandex.kz'],
            'Яндекс Турция' => [['referrer' => 'https://www.yandex.com.tr/'], 'organic', 'yandex', 'www.yandex.com.tr'],
            'Google' => [['referrer' => 'https://www.google.com.hk/'], 'organic', 'google', 'www.google.com.hk'],
            'приложение Google' => [['referrer' => 'android-app://com.google.android.googlequicksearchbox/'], 'organic', 'google', 'com.google.android.googlequicksearchbox'],
            'Yahoo' => [['referrer' => 'https://ru.search.yahoo.com/'], 'organic', 'yahoo', 'ru.search.yahoo.com'],
            'чужой сайт на yandex' => [['referrer' => 'https://iframe-yang.yandex/'], 'redirect', 'iframe-yang.yandex', 'iframe-yang.yandex'],
            'похожий домен' => [['referrer' => 'https://notinstagram.com/'], 'redirect', 'notinstagram.com', 'notinstagram.com'],
            'Instagram' => [['referrer' => 'https://l.instagram.com/?u=x'], 'social', 'instagram', 'l.instagram.com'],
            'Instagram с меткой' => [['referrer' => 'https://l.instagram.com/', 'utm_source' => 'ig', 'utm_medium' => 'social'], 'social', 'instagram', 'l.instagram.com'],
            'метка ig без типа' => [['utm_source' => 'ig'], 'social', 'instagram', null],
            'VK' => [['referrer' => 'https://away.vk.ru/'], 'social', 'vk', 'away.vk.ru'],
            'реклама VK' => [['referrer' => 'https://away.vk.com/', 'utm_source' => 'vk', 'utm_medium' => 'cpc'], 'adv', 'vk', 'away.vk.com'],
            'реклама у блогера' => [['utm_source' => 'tg', 'utm_medium' => 'gogaladze'], 'adv', 'tg', null],
            'Директ без меток' => [['referrer' => 'https://yandex.ru/', 'click' => 'yclid'], 'adv', 'yandex', 'yandex.ru'],
            'рассылка' => [['utm_source' => 'Unisender', 'utm_medium' => 'email'], 'email', 'Unisender', null],
            'почта' => [['referrer' => 'https://e.mail.ru/'], 'email', 'mailru_mail', 'e.mail.ru'],
            'почта Яндекса' => [['referrer' => 'https://mail.yandex.ru/'], 'email', 'yandex_mail', 'mail.yandex.ru'],
            'Telegram' => [['referrer' => 'android-app://org.telegram.messenger/'], 'messenger', 'telegram', 'org.telegram.messenger'],
            'MAX' => [['utm_source' => 'max'], 'messenger', 'max', null],
            'ChatGPT' => [['utm_source' => 'chatgpt.com'], 'ai', 'chatgpt', null],
            'сайт' => [['referrer' => 'https://irecommend.ru/content/x'], 'redirect', 'irecommend.ru', 'irecommend.ru'],
            'метка сайта' => [['referrer' => 'https://ohmywishes.com/', 'utm_source' => 'ohmywishes'], 'redirect', 'ohmywishes', 'ohmywishes.com'],
            'незнакомая метка' => [['utm_source' => 'followish'], 'other', null, null],
            'свой сайт' => [['referrer' => 'https://shop.test/catalog'], 'direct', null, null],
            'возврат с оплаты' => [['referrer' => 'https://auth.robokassa.ru/'], 'direct', null, null],
            'мусор' => [['referrer' => 'not a url <script>'], 'direct', null, null],
        ];
    }

    #[DataProvider('sources')]
    public function test_source_is_recognised(array $input, string $channel, ?string $subchannel, ?string $domain): void
    {
        config(['app.url' => 'https://shop.test', 'app.legacy_hosts' => []]);

        $source = (new TrafficSourceClassifier)->classify($input);

        $this->assertSame([$channel, $subchannel, $domain], [$source['channel']->value, $source['subchannel'], $source['referrer_domain']]);
    }

    public function test_labels_are_cleaned_and_cut(): void
    {
        $source = (new TrafficSourceClassifier)->classify(['utm_source' => "tg\n\x00", 'utm_campaign' => str_repeat('я', 500)]);

        $this->assertSame('tg', $source['utm_source']);
        $this->assertSame(190, mb_strlen($source['utm_campaign']));
    }
}
