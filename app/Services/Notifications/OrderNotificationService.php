<?php

namespace App\Services\Notifications;

use App\Models\Client;
use App\Models\GiftCard\GiftCard;
use App\Models\Order;
use App\Models\PaymentRefund;
use Illuminate\Support\Facades\Log;

class OrderNotificationService
{
    public function __construct(
        protected OrderMessageBuilder $orderMessageBuilder,
        protected GiftCardMessageBuilder $giftCardMessageBuilder,
        protected CustomerChannelResolver $customerChannelResolver,
        protected TransactionalNotificationDispatcher $transactionalNotificationDispatcher,
    ) {}

    public function notifyOrderCreated(Order $order, ?Client $client = null): void
    {
        $client ??= $order->client;
        $message = $this->orderMessageBuilder->buildOrderCreated($order);

        $this->dispatchToCustomerChannels($order, $client, $message, [
            'type' => 'order_created',
            'order_id' => $order->id,
            'view_token' => $order->view_token,
            'subject' => 'Заказ № '.($order->order_number ?? $order->id),
        ], emailContent: fn () => $this->orderMessageBuilder->buildOrderCreatedEmail($order));
    }

    /**
     * Письмо «Оплата получена». Один раз на заказ и канал (dispatcher). Не отправляется для подарочных
     * карт (у них свои сообщения), заказов без суммы, давних оплат и старых заказов (см. config/order_notifications.php).
     */
    public function notifyOrderPaid(Order $order): void
    {
        if (! $this->shouldNotifyPaid($order)) {
            return;
        }

        $content = $this->orderMessageBuilder->buildOrderPaid($order);

        foreach ($this->customerChannelResolver->resolve($order->client, $order->email) as $recipient) {
            $data = [
                'type' => 'order_paid',
                'order_id' => $order->id,
                'view_token' => $order->view_token,
                'subject' => $content['subject'],
                'mirror_conversation' => [
                    'source' => $recipient['source'],
                    'external_id' => $recipient['recipient_id'],
                    'client_id' => $order->client_id,
                ],
            ];
            if ($recipient['channel'] === 'email') {
                $data['html'] = $content['html'];
            }

            $this->transactionalNotificationDispatcher->dispatch(
                'order_paid',
                'order',
                (int) $order->id,
                $recipient,
                OrderMessageText::forChannel($recipient['channel'], $content['message']),
                $data,
            );
        }

        Log::info('Order paid notifications queued', ['order_id' => $order->id, 'client_id' => $order->client_id]);
    }

    /**
     * Сообщение клиенту со ссылкой на доплату. Одно в минуту на сумму и канал: двойной клик менеджера
     * второго сообщения не создаёт, а повторная отправка позже, если клиент не заметил, проходит.
     */
    public function notifyTopupRequested(Order $order, float $amount, ?string $reason = null): void
    {
        $content = $this->orderMessageBuilder->buildOrderTopup($order, $amount, $reason);
        $key = 'order_topup:'.(int) round($amount * 100).':'.now()->format('YmdHi');

        foreach ($this->customerChannelResolver->resolve($order->client, $order->email) as $recipient) {
            $data = [
                'type' => 'order_topup',
                'order_id' => $order->id,
                'view_token' => $order->view_token,
                'subject' => $content['subject'],
                'mirror_conversation' => [
                    'source' => $recipient['source'],
                    'external_id' => $recipient['recipient_id'],
                    'client_id' => $order->client_id,
                ],
            ];
            if ($recipient['channel'] === 'email') {
                $data['html'] = $content['html'];
            }

            $this->transactionalNotificationDispatcher->dispatch(
                $key,
                'order',
                (int) $order->id,
                $recipient,
                OrderMessageText::forChannel($recipient['channel'], $content['message']),
                $data,
            );
        }

        Log::info('Order top-up notifications queued', ['order_id' => $order->id, 'amount' => $amount]);
    }

    /**
     * Сообщение «Мы оформили возврат»: по одному на возврат и канал (ключ — номер записи возврата),
     * поэтому повтор вебхука провайдера второго сообщения не создаёт.
     */
    public function notifyOrderRefunded(Order $order, PaymentRefund $refund): void
    {
        if (! config('order_notifications.refund.enabled', true) || (float) $refund->amount <= 0) {
            return;
        }

        $content = $this->orderMessageBuilder->buildOrderRefunded($order, (float) $refund->amount);

        foreach ($this->customerChannelResolver->resolve($order->client, $order->email) as $recipient) {
            $data = [
                'type' => 'order_refund',
                'order_id' => $order->id,
                'view_token' => $order->view_token,
                'subject' => $content['subject'],
                'mirror_conversation' => [
                    'source' => $recipient['source'],
                    'external_id' => $recipient['recipient_id'],
                    'client_id' => $order->client_id,
                ],
            ];
            if ($recipient['channel'] === 'email') {
                $data['html'] = $content['html'];
            }

            $this->transactionalNotificationDispatcher->dispatch(
                'order_refund',
                'payment_refund',
                (int) $refund->id,
                $recipient,
                OrderMessageText::forChannel($recipient['channel'], $content['message']),
                $data,
            );
        }

        Log::info('Order refund notifications queued', ['order_id' => $order->id, 'refund_id' => $refund->id]);
    }

    public function shouldNotifyPaid(Order $order): bool
    {
        if (! config('order_notifications.paid.enabled', true)
            || ((float) $order->total_amount <= 0 && ! $order->isCoveredByGiftCard())) {
            return false;
        }

        if (GiftCard::query()->where('purchase_order_id', $order->id)->exists()) {
            return false;
        }

        $maxPaidAge = (int) config('order_notifications.paid.max_paid_age_minutes', 120);
        if ($maxPaidAge > 0 && $order->paid_at && $order->paid_at->lt(now()->subMinutes($maxPaidAge))) {
            return false;
        }

        $maxOrderAge = (int) config('order_notifications.paid.max_order_age_days', 7);
        if ($maxOrderAge > 0 && $order->created_at && $order->created_at->lt(now()->subDays($maxOrderAge))) {
            return false;
        }

        return true;
    }

    public function notifyGiftCardIssued(GiftCard $giftCard): void
    {
        $giftCard->loadMissing('purchaseOrder.client.profile');
        $order = $giftCard->purchaseOrder;

        if (! $order) {
            return;
        }

        // В мессенджеры уходит сам сертификат: картинка, сумма и промокод. На почту — короткое подтверждение,
        // письмо с сертификатом отправляет GiftCardDeliveryService.
        $buyerEmail = mb_strtolower(trim((string) ($order->client?->notificationEmail() ?: $order->email)));
        $forBuyer = $buyerEmail !== '' && $buyerEmail === mb_strtolower(trim((string) $giftCard->recipient_email));
        $certificate = $this->giftCardMessageBuilder->buildMessengerCertificate($giftCard, $forBuyer);
        $imagePath = $this->giftCardMessageBuilder->certificateImagePath((float) $giftCard->nominal);

        foreach ($this->customerChannelResolver->resolve($order->client, $order->email) as $recipient) {
            $isEmail = $recipient['channel'] === 'email';
            $data = [
                'type' => 'gift_card_issued',
                'order_id' => $order->id,
                'gift_card_id' => $giftCard->id,
                'subject' => 'Подарочная карта оформлена',
                'mirror_conversation' => [
                    'source' => $recipient['source'],
                    'external_id' => $recipient['recipient_id'],
                    'client_id' => $order->client_id,
                ],
            ];
            if (! $isEmail && $imagePath !== null) {
                // Telegram берёт картинку по ссылке, VK и MAX загружают файл.
                $data += $recipient['channel'] === 'telegram'
                    ? [
                        'image_url' => $this->giftCardMessageBuilder->certificateImageUrl((float) $giftCard->nominal),
                        'image_optional' => true,
                        'product_url' => rtrim((string) config('app.frontend_url'), '/').'/catalog',
                        'action_label' => 'Выбрать бельё',
                    ]
                    : ['attachments' => [['type' => 'image', 'file_path' => $imagePath]]];
            }

            $this->transactionalNotificationDispatcher->dispatch(
                'gift_card_issued',
                'gift_card',
                (int) $giftCard->id,
                $recipient,
                $isEmail
                    ? $this->giftCardMessageBuilder->buildIssued($giftCard)
                    : OrderMessageText::forChannel($recipient['channel'], $certificate),
                $data,
            );
        }

        Log::info('Customer notifications queued', [
            'order_id' => $order->id,
            'type' => 'gift_card_issued',
            'client_id' => $order->client_id,
        ]);
    }

    public function notifyGiftCardDelivered(GiftCard $giftCard): void
    {
        $giftCard->loadMissing('purchaseOrder.client.profile');
        $order = $giftCard->purchaseOrder;

        if (! $order) {
            return;
        }

        $this->dispatchToCustomerChannels($order, $order->client, $this->giftCardMessageBuilder->buildDeliveryConfirmation($giftCard), [
            'type' => 'gift_card_delivered',
            'order_id' => $order->id,
            'gift_card_id' => $giftCard->id,
            'subject' => 'Подарочная карта доставлена',
        ]);
    }

    /**
     * @param  (callable():array{subject:string, html:string})|null  $emailContent  отдельный текст для почты:
     *                                                                              остальные каналы получают $message
     */
    protected function dispatchToCustomerChannels(Order $order, ?Client $client, string $message, array $data, ?callable $emailContent = null): void
    {
        $giftCardId = $data['gift_card_id'] ?? null;
        $entityType = $giftCardId ? 'gift_card' : 'order';
        $entityId = (int) ($giftCardId ?: $order->id);

        foreach ($this->customerChannelResolver->resolve($client, $order->email) as $recipient) {
            $channelData = $data;
            if ($emailContent !== null && $recipient['channel'] === 'email') {
                $email = $emailContent();
                $channelData['subject'] = $email['subject'];
                $channelData['html'] = $email['html'];
            }

            $this->transactionalNotificationDispatcher->dispatch(
                $data['type'],
                $entityType,
                $entityId,
                $recipient,
                $message,
                array_merge($channelData, [
                    'mirror_conversation' => [
                        'source' => $recipient['source'],
                        'external_id' => $recipient['recipient_id'],
                        'client_id' => $client?->id,
                    ],
                ])
            );
        }

        Log::info('Customer notifications queued', [
            'order_id' => $order->id,
            'type' => $data['type'] ?? null,
            'client_id' => $client?->id,
        ]);
    }
}
