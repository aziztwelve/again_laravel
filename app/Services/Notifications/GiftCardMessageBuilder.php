<?php

namespace App\Services\Notifications;

use App\Models\GiftCard\GiftCard;
use App\Support\EmailBranding;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;

class GiftCardMessageBuilder
{
    public const EMAIL_SUBJECT = 'Подарочный сертификат на белье Again';

    /**
     * HTML письма получателю сертификата (канал email).
     */
    public function buildEmailHtml(GiftCard $giftCard): string
    {
        $nominal = (float) $giftCard->nominal;

        return view('emails.gift-card', [
            'subject' => self::EMAIL_SUBJECT,
            'name' => trim((string) $giftCard->recipient_name),
            'sender' => trim((string) $giftCard->sender_name),
            'message' => trim((string) $giftCard->message),
            'nominal' => number_format($nominal, floor($nominal) === $nominal ? 0 : 2, ',', ' ') . ' ₽',
            'code' => $giftCard->code,
            'imageUrl' => $this->certificateImageUrl($nominal),
            'shopUrl' => rtrim((string) config('app.frontend_url'), '/'),
            'supportLinks' => [
                ['label' => 'Написать в поддержку на WhatsApp', 'url' => EmailBranding::WHATSAPP_URL],
                ['label' => 'Написать в поддержку TG', 'url' => 'https://t.me/again8help_bot'],
                ['label' => 'Написать в поддержку MAX', 'url' => 'https://max.ru/' . config('services.messenger_deeplinks.max_bot')],
            ],
        ])->render();
    }

    /**
     * Картинка сертификата по номиналу (storage/app/public/gift-certificates/2000.jpg).
     * Отдаётся nginx по /storage/, поэтому открывается и при закрытой витрине.
     * Для номинала без картинки блок в письме просто не выводится.
     */
    public function certificateImageUrl(float $nominal): ?string
    {
        $path = $this->certificateImagePath($nominal);

        return $path ? url('/storage/' . $path) : null;
    }

    /**
     * Сертификат для мессенджеров покупателя (Telegram, MAX, VK): уходит сразу после оплаты вместе с картинкой.
     * Если карта куплена другому человеку, вместо обращения указан получатель.
     */
    public function buildMessengerCertificate(GiftCard $giftCard, bool $forBuyer): string
    {
        $name = trim((string) $giftCard->recipient_name);
        $site = rtrim((string) config('app.frontend_url'), '/');
        $heading = $forBuyer
            ? [($name !== '' ? "{$name}, заботиться" : 'Заботиться').' о себе — это здорово!🌸', '', 'Твой подарочный сертификат Again:']
            : ['Подарочный сертификат Again оформлен 🎁', 'Получатель: '.($name ?: $giftCard->recipient_email ?: $giftCard->recipient_phone ?: 'не указан'), ''];

        return implode("\n", [
            ...$heading,
            'Сумма: '.OrderMessageText::money((float) $giftCard->nominal),
            'Промокод: '.$giftCard->code,
            '',
            'Как использовать промокод?',
            "1. Выбери бельё на сайте {$site} и перейди к оформлению заказа.",
            '2. Введи промокод в поле «Подарочная карта».',
            '3. Сумма заказа пересчитается автоматически.',
        ]);
    }

    /** Путь картинки сертификата в storage/app/public или null, если для номинала её нет. */
    public function certificateImagePath(float $nominal): ?string
    {
        if ($nominal <= 0 || floor($nominal) !== $nominal) {
            return null;
        }

        $path = 'gift-certificates/'.(int) $nominal.'.jpg';

        return Storage::disk('public')->exists($path) ? $path : null;
    }

    public function buildIssued(GiftCard $giftCard): string
    {
        return implode("\n", [
            'Подарочная карта успешно оформлена!',
            'Получатель: ' . ($giftCard->recipient_name ?: $giftCard->recipient_email ?: $giftCard->recipient_phone ?: 'Не указан'),
            'Номинал: ' . $this->money((float) $giftCard->nominal),
            'Код: ' . $giftCard->code,
        ]);
    }

    public function buildDeliveryConfirmation(GiftCard $giftCard): string
    {
        $deliveredAt = ($giftCard->delivered_at ?? $giftCard->sent_at ?? now())->format('d.m.Y H:i');

        return implode("\n", [
            'Ваша подарочная карта успешно доставлена!',
            'Получатель: ' . ($giftCard->recipient_name ?: $giftCard->recipient_email ?: $giftCard->recipient_phone ?: 'Не указан'),
            'Номинал: ' . number_format((float) $giftCard->nominal, 2, '.', '') . ' ₽',
            'Код: ' . $giftCard->code,
            'Доставлено: ' . $deliveredAt,
        ]);
    }

    protected function money(float $amount): string
    {
        return Number::currency($amount, 'RUB', locale: 'ru');
    }
}
