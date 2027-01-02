<?php

namespace App\Services\Notifications;

use App\Models\Order;
use App\Support\PublicUrl;
use Illuminate\Support\Number;

class OrderMessageBuilder
{
    public function buildOrderCreated(Order $order): string
    {
        $order->loadMissing([
            'address',
            'client.profile',
            'deliveryMethod',
            'deliveryTarget',
            'items.product',
            'payment',
        ]);

        $lines = [
            'Новый заказ №' . ($order->order_number ?? $order->id),
            'Магазин '.PublicUrl::shopHost(),
            'Клиент: ' . $this->customerLine($order),
            'Способ доставки: ' . ($this->deliveryMethodLine($order) ?: 'Не указан'),
            'Адрес доставки: ' . ($this->deliveryAddressLine($order) ?: 'Не указан'),
            '',
            'Состав заказа:',
        ];

        foreach ($order->items as $item) {
            $name = $item->legacy_name ?: $item->product?->name ?: 'Товар';
            $price = (float) ($item->price ?? 0);
            $quantity = (int) ($item->quantity ?? 1);
            $lines[] = sprintf('- %s. %s x %d шт', $name, $this->money($price), $quantity);
        }

        $lines[] = '';
        $lines[] = 'Способ оплаты: ' . ($this->paymentMethodLabel($order->payment_method) ?: 'Не указан');
        $lines[] = 'Сумма: ' . $this->money((float) $order->total_amount);
        $lines[] = '';
        $lines[] = 'Данный номер для связи с нашими покупателями, пожалуйста, не блокируйте его. Если сообщение пришло к вам случайно, приносим извинения 🫶🏻';

        return implode("\n", $lines);
    }

    /**
     * Письмо «Заказ оформлен» (на почту): состав заказа, итог, доставка и кнопка «Перейти к оплате» со
     * ссылкой на страницу заказа. Остальные каналы получают прежний текст (buildOrderCreated).
     *
     * @return array{subject:string, html:string}
     */
    public function buildOrderCreatedEmail(Order $order): array
    {
        $order->loadMissing(['address', 'client.profile', 'deliveryMethod', 'items.product', 'items.variant', 'items.color']);
        $orderNumber = $order->order_number ?? $order->id;

        $name = trim((string) ($order->client?->profile?->first_name ?: $order->address?->recipient_first_name));
        $headline = $name !== ''
            ? "{$name}, вы выбрали комфорт. А мы уже готовим ваш заказ!"
            : 'Вы выбрали комфорт. А мы уже готовим ваш заказ!';

        // «Название модели — размер — цвет — количество»
        $items = [];
        foreach ($order->items as $item) {
            $parts = array_values(array_filter([
                $item->legacy_name ?: $item->product?->name ?: 'Товар',
                $item->variant?->name,
                $item->color?->name,
            ], fn ($part) => filled($part)));
            $parts[] = ((int) ($item->quantity ?? 1)).' шт';
            $items[] = implode(' — ', $parts);
        }

        $method = $this->deliveryMethodLine($order);
        $pickup = OrderMessageText::isPickup($order);
        $address = OrderMessageText::address($order, $pickup);
        $delivery = $address ?: $method;

        $body = view('emails.order-created', [
            'headline' => $headline,
            'orderNumber' => $orderNumber,
            'items' => $items,
            'total' => OrderMessageText::money((float) $order->total_amount),
            'delivery' => $delivery,
            'payUrl' => filled($order->view_token) ? PublicUrl::to('/orders/'.$order->view_token) : null,
            'isPaid' => $order->isPaid(),
        ])->render();

        return [
            'subject' => "AGAIN | Заказ {$orderNumber} принят!",
            'html' => view('emails.shell', ['title' => "Заказ {$orderNumber} принят", 'body' => $body])->render(),
        ];
    }

    /**
     * Письмо «Оплата получена»: сумма, куда и как доставим, что будет дальше и ссылка на заказ.
     *
     * @return array{message:string, html:string, subject:string}
     */
    /**
     * Сообщение «Нужна доплата по заказу» со ссылкой на страницу заказа, где клиент оплачивает остаток.
     * Причина (например, «Добавили товар по вашей просьбе») пишется клиенту: её вводит менеджер для этого.
     *
     * @return array{message: string, html: string, subject: string}
     */
    public function buildOrderTopup(Order $order, float $amount, ?string $reason = null): array
    {
        $orderNumber = $order->order_number ?? $order->id;
        $money = OrderMessageText::money($amount);
        $total = OrderMessageText::money((float) $order->total_amount);
        $orderUrl = filled($order->view_token) ? PublicUrl::to('/orders/'.$order->view_token) : null;
        $reason = filled($reason) ? trim((string) $reason) : null;

        $blocks = [[
            OrderMessageText::greeting($order),
            "По заказу №{$orderNumber} нужна доплата {$money}: сумма заказа теперь {$total}.",
        ]];
        if ($reason) {
            $blocks[] = ['Что изменилось: '.$reason];
        }
        if ($orderUrl) {
            $blocks[] = [['label' => 'Оплатить доплату', 'url' => $orderUrl]];
        }

        $body = view('emails.order-topup', [
            'greeting' => OrderMessageText::greeting($order),
            'money' => $money,
            'total' => $total,
            'orderNumber' => $orderNumber,
            'reason' => $reason,
            'orderUrl' => $orderUrl,
        ])->render();

        return [
            'message' => OrderMessageText::plain($blocks),
            'html' => view('emails.shell', ['title' => "Доплата по заказу {$orderNumber}", 'body' => $body])->render(),
            'subject' => "AGAIN | Доплата по заказу {$orderNumber}",
        ];
    }

    /**
     * Сообщение «Мы оформили возврат». Не «вернули»: возврат по СБП провайдер проводит позже, итог приходит
     * отдельным уведомлением. Причину возврата клиенту не пишем: она служебная и остаётся в истории заказа.
     *
     * @return array{message: string, html: string, subject: string}
     */
    public function buildOrderRefunded(Order $order, float $amount): array
    {
        $orderNumber = $order->order_number ?? $order->id;
        $money = OrderMessageText::money($amount);
        $orderUrl = filled($order->view_token) ? PublicUrl::to('/orders/'.$order->view_token) : null;

        $blocks = [[
            OrderMessageText::greeting($order),
            "Мы оформили возврат {$money} по заказу №{$orderNumber}.",
        ], [
            'Деньги придут на ту же карту или счёт, с которых была оплата. Срок зачисления зависит от вашего банка.',
        ]];
        if ($orderUrl) {
            $blocks[] = [['label' => 'Открыть заказ', 'url' => $orderUrl]];
        }

        $body = view('emails.order-refund', [
            'greeting' => OrderMessageText::greeting($order),
            'money' => $money,
            'orderNumber' => $orderNumber,
            'orderUrl' => $orderUrl,
        ])->render();

        return [
            'message' => OrderMessageText::plain($blocks),
            'html' => view('emails.shell', ['title' => "Возврат по заказу {$orderNumber}", 'body' => $body])->render(),
            'subject' => "AGAIN | Возврат по заказу {$orderNumber}",
        ];
    }

    public function buildOrderPaid(Order $order): array
    {
        $order->loadMissing(['address', 'client.profile', 'deliveryMethod']);
        $orderNumber = $order->order_number ?? $order->id;
        $certificate = $order->hasGiftCard() ? (float) $order->gift_card_amount : 0.0;

        $blocks = [[
            OrderMessageText::greeting($order),
            "Мы получили оплату заказа №{$orderNumber} на сумму ".OrderMessageText::money((float) $order->total_amount + $certificate).'. Спасибо!',
            ...($certificate > 0 ? [
                'Сертификатом: '.OrderMessageText::money($certificate)
                    .((float) $order->total_amount > 0 ? ', доплата: '.OrderMessageText::money((float) $order->total_amount) : '').'.',
            ] : []),
        ]];

        $method = $this->deliveryMethodLine($order);
        if ($method) {
            $pickup = OrderMessageText::isPickup($order);
            $address = OrderMessageText::address($order, $pickup);
            $label = $pickup ? 'Пункт выдачи: ' : 'Адрес доставки: ';
            if ($pickup && data_get($order->delivery_data, 'provider') === 'pochta') {
                $postamat = data_get($order->delivery_data, 'delivery_type') === 'postamat';
                $label = $postamat ? 'Постамат Почты России: ' : 'Отделение Почты России: ';
                $index = data_get($order->delivery_data, 'pvz.code');
                if ($address && filled($index)) {
                    $address .= $postamat ? ", номер {$index}" : ", индекс {$index}";
                }
            }
            $blocks[] = array_values(array_filter([
                'Доставка: '.$method,
                $address ? $label.$address : null,
            ]));
        }

        $blocks[] = ['Что дальше: передадим заказ в доставку и пришлём номер для отслеживания.'];

        if (filled($order->view_token)) {
            $blocks[] = [['label' => 'Открыть заказ', 'url' => PublicUrl::to('/orders/'.$order->view_token)]];
        }

        // Текст для мессенджеров прежний; письмо на почту — новое (шапка с логотипом, кнопка «Посмотреть заказ»).
        $body = view('emails.order-paid', [
            'greeting' => OrderMessageText::greeting($order),
            'orderUrl' => filled($order->view_token) ? PublicUrl::to('/orders/'.$order->view_token) : null,
        ])->render();

        return [
            'message' => OrderMessageText::plain($blocks),
            'html' => view('emails.shell', ['title' => "Заказ {$orderNumber} оплачен", 'body' => $body])->render(),
            'subject' => "AGAIN | Заказ {$orderNumber} оплачен",
        ];
    }

    protected function customerLine(Order $order): string
    {
        $profile = $order->client?->profile;
        $address = $order->address;

        // В заказе могут быть данные получателя, отличающиеся от старого
        // профиля клиента (например, заказ оформляет другой человек). В
        // уведомлении показываем именно актуального получателя заказа.
        $recipientName = trim(implode(' ', array_filter([
            $address?->recipient_first_name,
            $address?->recipient_last_name,
        ])));

        $name = $recipientName
            ?: $profile?->full_name
            ?: 'Клиент';

        $phone = $address?->recipient_phone ?: $profile?->phone;

        return $phone ? "{$name} ({$phone})" : $name;
    }

    protected function deliveryMethodLine(Order $order): ?string
    {
        $deliveryMethodName = $order->deliveryMethod?->name ?? $order->legacy_delivery_method ?? null;
        $deliveryTargetName = $order->deliveryTarget?->name ?? null;

        if ($deliveryMethodName && $deliveryTargetName && $deliveryMethodName !== $deliveryTargetName) {
            return "{$deliveryMethodName} ({$deliveryTargetName})";
        }

        return $deliveryMethodName ?: $deliveryTargetName;
    }

    protected function deliveryAddressLine(Order $order): ?string
    {
        $address = $order->address;
        if (!$address) {
            return null;
        }

        return trim(implode(', ', array_filter([
            $address->country,
            $address->city,
            $address->region,
            $address->address,
        ])));
    }

    protected function paymentMethodLabel(?string $paymentMethod): ?string
    {
        if (!$paymentMethod) {
            return null;
        }

        return [
            'card_ru' => 'Оплата картами РФ, TPay, СБП',
            'cloudpayments_tpay' => 'T-Pay',
            'cloudpayments_sbp' => 'СБП',
            'cloudpayments_sberpay' => 'SberPay',
            'cloudpayments_mirpay' => 'Mir Pay',
            'sberpay' => 'SberPay, рассрочка, иностранная карта',
            'yandex_pay' => 'Яндекс Пэй и Сплит',
            'yandex_pay_split' => 'Яндекс Сплит',
            'robokassa' => 'Оплата SberPay, иностранная карта, Рассрочка Подели',
            'cash_on_delivery' => 'Наличными или картой при получении',
            'pickup_payment' => 'Оплата в точке самовывоза',
            'podeli' => 'Подели',
            'robokassa_mokka' => 'Robokassa X Мокка',
            'robokassa_yandex_split' => 'Robokassa X Яндекс Сплит',
            'card' => 'Оплата картой РФ',
            'yookassa' => 'Оплата картой РФ',
            'online' => 'Оплата картой РФ',
            'split' => 'Яндекс Пэй и Сплит',
            'cash' => 'Наличными или картой при получении',
            'cod' => 'Наличными или картой при получении',
            'sbp' => 'SberPay, рассрочка, иностранная карта',
            'bank_transfer' => 'Оплата картой РФ',
        ][$paymentMethod] ?? $paymentMethod;
    }

    protected function money(float $amount): string
    {
        return Number::currency($amount, 'RUB', locale: 'ru');
    }
}
