<?php

namespace App\Services\RedEnvelope;

use App\Models\Client;
use App\Models\PromoCode;
use App\Models\RedEnvelope;
use App\Models\RedEnvelopeGift;
use App\Models\RedEnvelopeIssue;
use App\Services\Notifications\OrderMessageText;
use App\Support\EmailBranding;
use App\Support\PublicUrl;
use Carbon\CarbonInterface;

/**
 * Письмо с подарком из красного конверта. Тексты хранятся в конверте и его подарках (правятся в админке),
 * код, номинал, срок и условие берутся из промокода, чтобы письмо не расходилось с тем, что применит чекаут.
 */
class RedEnvelopeMailBuilder
{
    private const MONTHS = [
        1 => 'января', 2 => 'февраля', 3 => 'марта', 4 => 'апреля', 5 => 'мая', 6 => 'июня',
        7 => 'июля', 8 => 'августа', 9 => 'сентября', 10 => 'октября', 11 => 'ноября', 12 => 'декабря',
    ];

    /** Страница с условиями акций на витрине. */
    public const RULES_PATH = '/promo-terms';

    /**
     * @param  string|null  $nameOverride  имя для предпросмотра (в боевом письме берётся из заказа)
     * @return array{subject:string, html:string, message:string}
     */
    public function build(RedEnvelopeIssue $issue, ?string $nameOverride = null): array
    {
        $issue->loadMissing(['envelope', 'gift.promoCode', 'order.client.profile', 'order.address', 'client']);

        return $this->buildFromParts(
            $issue->envelope,
            $issue->gift,
            $nameOverride ?? $this->recipientName($issue),
            $issue->order?->client ?? $issue->client,
        );
    }

    /**
     * Письмо из частей: боевая выдача и предпросмотр из админки (конверт и подарок могут быть не сохранены).
     * $gift->promoCode должен быть загружен.
     *
     * @param  string  $name    имя в обращении, пусто — письмо без имени
     * @param  Client|null  $client  клиент без входа в ЛК (verified_at пуст) получает подсказку про вход
     * @return array{subject:string, html:string, message:string}
     */
    public function buildFromParts(RedEnvelope $envelope, RedEnvelopeGift $gift, string $name, ?Client $client): array
    {
        $promo = $gift->promoCode;

        $vars = [
            'name' => $name,
            'code' => (string) $promo->code,
            'amount' => $this->amount($promo),
        ];

        $intro = $this->render((string) $gift->email_intro, $vars);
        $bodyParagraphs = $this->paragraphs($this->render((string) $gift->email_body, $vars));
        $prize = $this->paragraphs($this->render((string) $envelope->email_prize_text, $vars));
        $signoff = $this->render((string) $gift->email_signoff, $vars);
        $validity = $this->validityLine($promo);
        $footnote = $this->render((string) $envelope->email_footnote, $vars);
        $link = $envelope->email_link_url ?: PublicUrl::to('/catalog');
        $button = $envelope->email_button_label ?: 'Выбрать бельё';
        $preheader = (string) $gift->email_preheader;
        $loginHint = $client !== null && $client->verified_at === null
            ? 'Чтобы применить промокод, войди в личный кабинет по этой почте.'
            : null;
        $subject = $this->render((string) $gift->email_subject, $vars) ?: 'Твой красный конверт';
        $rulesUrl = PublicUrl::to(self::RULES_PATH);

        $content = view('emails.red-envelope-gift', [
            'preheader' => $preheader,
            'intro' => $intro,
            'imageUrl' => $this->imageUrl($gift->email_image),
            'imageAlt' => "Сертификат {$vars['amount']}, промокод {$vars['code']}",
            'link' => $link,
            'code' => $vars['code'],
            'validity' => $validity,
            'loginHint' => $loginHint,
            'body' => $bodyParagraphs,
            'prize' => $prize,
            'signoff' => $signoff,
            'button' => mb_strtoupper($button),
            'footnoteHtml' => $this->footnoteHtml($footnote, $rulesUrl),
        ])->render();

        $blocks = array_values(array_filter([
            [$intro],
            ['Промокод: '.$vars['code'], $validity],
            $loginHint ? [$loginHint] : null,
            $bodyParagraphs ?: null,
            $prize ?: null,
            [$signoff],
            [['label' => $button, 'url' => $link]],
            $footnote !== '' ? [$footnote] : null,
        ]));

        return [
            'subject' => $subject,
            'html' => view('emails.shell', ['title' => $subject, 'body' => $content, 'unsubscribe' => false])->render(),
            'message' => OrderMessageText::plain($blocks),
        ];
    }

    /**
     * Картинка сертификата: имя файла из public/img/email витрины, загруженный в админке файл (storage/...)
     * или готовая ссылка.
     */
    public function imageUrl(?string $image): ?string
    {
        if (! filled($image)) {
            return null;
        }
        if (str_starts_with($image, 'http://') || str_starts_with($image, 'https://')) {
            return $image;
        }
        if (str_starts_with($image, 'storage/')) {
            return PublicUrl::to($image);
        }

        return EmailBranding::asset($image);
    }

    /** «С 1 по 31 января, на любой заказ от 3 000 ₽» */
    public function validityLine(PromoCode $promo): string
    {
        $period = $this->period($promo->starts_at, $promo->expires_at);
        $min = (float) $promo->min_order_amount;
        $condition = $min > 0
            ? 'на любой заказ от '.OrderMessageText::money($min)
            : 'на любой заказ';

        return $period !== ''
            ? "{$period}, {$condition}"
            : mb_strtoupper(mb_substr($condition, 0, 1)).mb_substr($condition, 1);
    }

    private function period(?CarbonInterface $from, ?CarbonInterface $to): string
    {
        if ($from && $to) {
            if ($from->year === $to->year && $from->month === $to->month) {
                return "С {$from->day} по {$to->day} ".self::MONTHS[$to->month];
            }

            return "С {$from->day} ".self::MONTHS[$from->month]." по {$to->day} ".self::MONTHS[$to->month];
        }
        if ($to) {
            return "До {$to->day} ".self::MONTHS[$to->month];
        }
        if ($from) {
            return "С {$from->day} ".self::MONTHS[$from->month];
        }

        return '';
    }

    private function amount(PromoCode $promo): string
    {
        return $promo->discount_type === 'percentage'
            ? rtrim(rtrim(number_format((float) $promo->discount_amount, 2, ',', ''), '0'), ',').'%'
            : OrderMessageText::money((float) $promo->discount_amount);
    }

    private function recipientName(RedEnvelopeIssue $issue): string
    {
        $order = $issue->order;

        return trim((string) ($order?->client?->profile?->first_name ?: $order?->address?->recipient_first_name));
    }

    /** Подстановки {name}, {code}, {amount}. Без имени «{name}, спасибо» превращается в «Спасибо». */
    public function render(string $text, array $vars): string
    {
        if (trim((string) $vars['name']) === '') {
            $text = preg_replace('/\{name\},?\s*/u', '', $text);
            $text = preg_replace_callback('/^\s*(\p{Ll})/u', fn ($m) => mb_strtoupper($m[1]), $text) ?? $text;
        }

        return trim(strtr($text, [
            '{name}' => $vars['name'],
            '{code}' => $vars['code'],
            '{amount}' => $vars['amount'],
        ]));
    }

    /** @return array<int, string> непустые строки */
    private function paragraphs(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', $text) ?: [])));
    }

    /** Мелкий текст: «again8.ru» в конце ведёт на страницу условий акций. */
    private function footnoteHtml(string $footnote, string $rulesUrl): string
    {
        if ($footnote === '') {
            return '';
        }

        return preg_replace(
            '/again8\.ru/u',
            '<a href="'.e($rulesUrl).'" style="color:#7a756e;text-decoration:underline">again8.ru</a>',
            e($footnote),
        );
    }
}
