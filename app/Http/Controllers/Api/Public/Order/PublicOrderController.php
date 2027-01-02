<?php

namespace App\Http\Controllers\Api\Public\Order;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Payment\RobokassaService;
use App\Services\Payment\YandexPayService;
use Illuminate\Http\JsonResponse;

class PublicOrderController extends Controller
{
    /**
     * Публичный просмотр заказа по 32-символьному view_token.
     * Используется на витрине: /orders/{view_token}.
     *
     * Возвращаем безопасный плоский payload — без vendor-полей вроде
     * client_id, payment_id, IP-адресов и т.п.
     */
    public function show(string $viewToken): JsonResponse
    {
        // Валидация формата токена — 32 hex-символа.
        if (! preg_match('/^[a-f0-9]{32}$/i', $viewToken)) {
            return response()->json([
                'success' => false,
                'message' => 'Заказ не найден',
            ], 404);
        }

        /** @var Order|null $order */
        $order = Order::query()
            ->with([
                'items.product.images',
                'items.variant.images',
                'items.variant.table_color',
                'items.color',
                'address',
                'deliveryMethod',
                'deliveryTarget',
                'client.profile',
                'promoCode',
                'yandexOrder',
                'cdekOrder',
            ])
            ->where('view_token', $viewToken)
            ->first();

        if (! $order) {
            return response()->json([
                'success' => false,
                'message' => 'Заказ не найден',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'order' => $this->formatOrder($order),
        ]);
    }

    public function recordActivity(\Illuminate\Http\Request $request, string $viewToken): JsonResponse
    {
        $data = $request->validate(['event' => 'required|in:opened,payment_started']);
        $order = Order::where('view_token', $viewToken)->firstOrFail();
        $column = $data['event'] === 'opened' ? 'order_page_opened_at' : 'payment_interface_started_at';
        // Atomic first-write: refreshes and concurrent tabs never reset the timer.
        Order::whereKey($order->id)->whereNull($column)->update([$column => now()]);

        return response()->json(['success' => true]);
    }

    private function formatOrder(Order $order): array
    {
        $address = $order->address;
        $profile = $order->client?->profile;

        $recipientName = trim(implode(' ', array_filter([
            $address?->recipient_last_name,
            $address?->recipient_first_name,
            $address?->recipient_middle_name,
        ]))) ?: trim(implode(' ', array_filter([
            $order->last_name ?? $profile?->last_name,
            $order->first_name ?? $profile?->first_name,
        ]))) ?: null;

        $recipientPhone = $address?->recipient_phone
            ?? $order->phone
            ?? $profile?->phone
            ?? null;

        $deliveryAddressText = null;
        if ($address) {
            $deliveryAddressText = trim(implode(', ', array_filter([
                $address->country,
                $address->region,
                $address->city,
                $address->address,
            ])));
            if ($deliveryAddressText === '') {
                $deliveryAddressText = null;
            }
        }

        $deliveryMethodLabel = $order->deliveryMethod?->name
            ?? $order->legacy_delivery_method
            ?? null;

        $deliveryTargetLabel = $order->deliveryTarget?->name ?? null;

        $items = $order->items->map(function ($item) {
            $name = $item->product?->name ?? $item->legacy_name ?? '—';
            $variantName = $item->variant?->name;
            // Цвет позиции; у заказов без своего color_id — цвет самого варианта.
            $colorName = $item->color?->name ?? $item->variant?->table_color?->name;
            $extras = array_filter([$variantName, $colorName]);
            if (! empty($extras)) {
                $name .= ' ('.implode(' / ', $extras).')';
            }

            $unitPrice = (float) ($item->price ?? 0);
            $discount  = (float) ($item->discount ?? 0);

            return [
                'id'         => $item->id,
                // Эти поля нужны только для действия «Повторить заказ» на
                // публичной странице. По ним витрина заново положит товар в
                // локальную корзину, а актуальность цены и наличия проверит
                // обычный checkout.
                'product_id' => $item->product_id,
                'product_variant_id' => $item->product_variant_id,
                'color_id' => $item->color_id ?? $item->variant?->color_id,
                'product_name' => $item->product?->name ?? $item->legacy_name ?? null,
                'variant_name' => $variantName,
                'color_name' => $colorName,
                'name'       => $name,
                'sku'        => $item->product?->sku ?? $item->variant?->sku ?? $item->legacy_sku ?? null,
                'quantity'   => (int) $item->quantity,
                'price'      => $unitPrice,
                'discount'   => $discount,
                'unit_price' => $unitPrice,
                'total'      => $unitPrice * (int) $item->quantity,
                'is_gift'    => (bool) $item->is_gift,
                'image'      => $item->variant?->images?->first()?->url
                    ?? $item->product?->images?->first()?->url
                    ?? null,
            ];
        })->values()->all();

        return [
            'view_token' => $order->view_token,
            'order_number' => $order->order_number ?? (string) $order->id,
            'created_at' => optional($order->created_at)->toIso8601String(),
            'status' => [
                'value' => $order->status?->value ?? (string) $order->status,
                'label' => $order->status?->label() ?? null,
            ],
            'payment_status' => [
                'value' => $order->payment_status?->value ?? (string) $order->payment_status,
                'label' => $order->payment_status?->label() ?? null,
            ],
            'payment_method' => $order->payment_method,
            // Public ID сам по себе не секрет, но фронту не нужен даже он до
            // включения интеграции. Так кнопка оплаты не показывается, пока
            // серверный терминал не настроен.
            'cloudpayments_available' => array_key_exists(
                $order->payment_method ?? '',
                CloudPaymentsController::WIDGET_METHODS,
            )
                && (bool) config('payment.providers.cloudpayment.enabled')
                && filled(config('payment.providers.cloudpayment.public_id')),
            // Публичные параметры Web SDK: merchant_id, env, сумма и методы.
            // Merchant API key остаётся на сервере и во фронт не уходит.
            'yandex_pay' => app(YandexPayService::class)->publicConfig($order),
            // Robokassa (SberPay, иностранная карта, Подели): кнопка ведёт на
            // страницу оплаты Robokassa. Пароли и подпись во фронт не уходят.
            'robokassa_available' => app(RobokassaService::class)->isAvailableForOrder($order),
            'total_amount' => (float) $order->total_amount,
            // Доплата: менеджер отправил ссылку, и по заказу есть остаток. Витрина показывает «Доплатить X ₽».
            'topup' => [
                'available' => $order->isTopupOpen(),
                'amount' => $order->isTopupOpen() ? $order->amountToPay() : 0.0,
            ],
            // discount_amount уже = total_items_discount + total_promo_discount
            // (см. OrderDiscountService::recalculate), складывать компоненты
            // повторно нельзя — выдаст удвоенную скидку в публичном виде.
            'discount_amount' => (float) $order->discount_amount,
            // Раскладка скидки на «обычные» (auto+ручные) и промокод —
            // витрина показывает их отдельными строками в блоке «Итого».
            'items_discount' => (float) ($order->total_items_discount ?? 0),
            'promo_discount' => (float) ($order->total_promo_discount ?? 0),
            'promo_code'     => $order->promoCode ? [
                'code' => $order->promoCode->code,
            ] : null,
            // Часть заказа, оплаченная сертификатом: total_amount — уже остаток к оплате.
            'gift_card_amount' => (float) $order->gift_card_amount,
            'delivery_cost' => (float) $order->delivery_cost,
            'delivery_method' => $deliveryMethodLabel,
            'delivery_target' => $deliveryTargetLabel,
            'delivery_address' => $deliveryAddressText,
            'recipient' => [
                'name' => $recipientName,
                'phone' => $recipientPhone,
                // Для гостевого заказа клиента нет — берём email из самого заказа.
                'email' => $order->client?->email ?? $order->email,
            ],
            'items' => $items,
            'delivery_term' => $order->deliveryTerm(),
            'tracking_number' => $order->customerTrackingNumber(),
            'delivery_tracking' => $order->yandexOrder ? [
                'status' => $order->yandexOrder->internal_status,
                'status_raw' => $order->yandexOrder->status,
                'tracking_url' => $order->yandexOrder->tracking_url,
            ] : ($order->cdekOrder ? $this->cdekTracking($order->cdekOrder) : null),
        ];
    }

    /**
     * Трекинг СДЭК для покупателя. Отклонённая СДЭК заявка (ошибка данных) —
     * внутренняя проблема магазина: покупателю она показывается как «заказ
     * оформляется», без технических кодов.
     */
    private function cdekTracking(\App\Models\CdekOrder $cdekOrder): array
    {
        $rejected = $cdekOrder->internal_status === \App\Models\ShipmentStatus::FAILED;

        return [
            'status' => $rejected ? \App\Models\ShipmentStatus::NEW : $cdekOrder->internal_status,
            'status_raw' => $rejected ? null : $cdekOrder->status_code,
            'tracking_url' => $cdekOrder->tracking_url,
        ];
    }
}
