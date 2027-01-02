<?php

namespace App\Services\GiftCard;


use App\Jobs\GiftCard\SendGiftCardJob;
use App\Models\GiftCard\GiftCard;
use App\Models\GiftCard\GiftCardTransaction;
use App\Models\Order;
use App\Services\Notifications\OrderNotificationService;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GiftCardService
{
    public function __construct(
        protected GiftCardCodeGenerator $codeGenerator,
        protected OrderNotificationService $orderNotificationService
    ) {}

    /**
     * Создание подарочной карты после покупки
     */
    public function createFromOrder(Order $order, array $giftCardData, float $nominal): GiftCard
    {
        DB::beginTransaction();

        try {
            // Генерируем уникальный код
            $code = $this->codeGenerator->generate();

            // Определяем получателя
            $recipientData = $this->resolveRecipientData($order, $giftCardData);

            // Определяем время отправки
            $scheduledAt = $this->resolveScheduledAt($giftCardData);

            // Создаём карту
            $giftCard = GiftCard::create([
                'code' => $code,
                'purchase_order_id' => $order->id,
                'nominal' => $nominal,
                'balance' => $nominal,
                'type' => $giftCardData['type'] ?? GiftCard::TYPE_ELECTRONIC,
                'status' => GiftCard::STATUS_INACTIVE,

                // Отправитель. Для гостевых заказов order->client = null,
                // поэтому используем nullsafe ?-> и fallback на сам order
                // (там есть email/phone, заполненные на чекауте).
                'sender_name' => $giftCardData['sender_name'] ?? null,
                'sender_email' => $giftCardData['sender_email']
                    ?? $order->client?->notificationEmail()
                    ?? $order->email,
                'sender_phone' => $giftCardData['sender_phone']
                    ?? $order->client?->profile?->phone
                    ?? $order->phone
                    ?? $order->address?->recipient_phone,

                // Получатель
                'recipient_name' => $recipientData['name'],
                'recipient_email' => $recipientData['email'],
                'recipient_phone' => $recipientData['phone'],

                // Доставка
                'message' => $giftCardData['message'] ?? null,
                'delivery_channel' => $giftCardData['delivery_channel'] ?? GiftCard::CHANNEL_EMAIL,
                'scheduled_at' => $scheduledAt,
                'timezone' => $giftCardData['timezone'] ?? null,
            ]);

            // Создаём транзакцию покупки
            GiftCardTransaction::createPurchase($giftCard, $order);

            DB::commit();

            // Покупателю («карта оформлена», с кодом) и получателю карта уходит только после оплаты заказа:
            // см. activatePaidOrderCards(). Раньше сообщения с кодом уходили сразу при создании заказа.

//            Log::info('Gift card created', [
//                'gift_card_id' => $giftCard->id,
//                'code' => $giftCard->code,
//                'order_id' => $order->id,
//            ]);

            return $giftCard;

        } catch (Exception $e) {
            DB::rollBack();

            Log::error('Failed to create gift card', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            throw $e;
        }
    }

    /**
     * Заказ с подарочной картой оплачен: включает карту, сообщает покупателю и ставит доставку получателю.
     *
     * До оплаты карта неактивна (по ней нельзя заплатить) и никуда не отправляется. Вызывается при оплате
     * (OrderPaid) и сразу при создании заказа, если он уже оплачен. Повторный вызов ничего не делает:
     * карта переводится из inactive в active одним запросом, поэтому два платёжных события подряд не
     * отправят её дважды. Аннулированные карты не трогаем.
     *
     * @return int сколько карт включено
     */
    public function activatePaidOrderCards(Order $order): int
    {
        $activated = 0;

        $cards = GiftCard::query()
            ->where('purchase_order_id', $order->id)
            ->where('status', GiftCard::STATUS_INACTIVE)
            ->get();

        foreach ($cards as $card) {
            $claimed = GiftCard::query()
                ->whereKey($card->id)
                ->where('status', GiftCard::STATUS_INACTIVE)
                ->update(['status' => GiftCard::STATUS_ACTIVE]);
            if (! $claimed) {
                continue;
            }

            $card->refresh();
            $this->orderNotificationService->notifyGiftCardIssued($card);
            // Немедленная карта уходит сразу, отложенная — в назначенное время (дата уже сохранена в карте).
            $this->scheduleDelivery($card, ['delivery_type' => $card->scheduled_at ? 'scheduled' : 'immediate']);
            $activated++;

            Log::info('Gift card activated after payment', ['gift_card_id' => $card->id, 'order_id' => $order->id]);
        }

        return $activated;
    }

    /**
     * Применение подарочной карты к заказу
     */
    public function applyToOrder(GiftCard $giftCard, Order $order, float $orderTotal): array
    {
        DB::beginTransaction();

        try {
            // Проверяем, можно ли использовать карту
            if (!$giftCard->isActive()) {
                throw new Exception('Подарочная карта неактивна');
            }

            if ($giftCard->balance <= 0) {
                throw new Exception('На подарочной карте недостаточно средств');
            }

            // Рассчитываем сумму к списанию
            $amountToUse = min($giftCard->balance, $orderTotal);

            // Списываем с карты
            $giftCard->deduct($amountToUse);

            // Создаём транзакцию использования
            GiftCardTransaction::createUsage($giftCard, $order, $amountToUse);

            DB::commit();

//            Log::info('Gift card applied to order', [
//                'gift_card_id' => $giftCard->id,
//                'order_id' => $order->id,
//                'amount_used' => $amountToUse,
//                'remaining_balance' => $giftCard->balance,
//            ]);

            return [
                'success' => true,
                'amount_used' => $amountToUse,
                'remaining_balance' => $giftCard->balance,
                'order_total_after' => max(0, $orderTotal - $amountToUse),
            ];

        } catch (Exception $e) {
            DB::rollBack();

            Log::error('Failed to apply gift card', [
                'gift_card_id' => $giftCard->id,
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Валидация подарочной карты
     */
    public function validate(string $code): array
    {
        $cleanCode = $this->codeGenerator->cleanCode($code);
        $giftCard = GiftCard::where('code', $cleanCode)->first();

        if (!$giftCard) {
            return [
                'valid' => false,
                'message' => 'Подарочная карта с таким кодом не найдена',
            ];
        }

        if ($giftCard->status === GiftCard::STATUS_CANCELLED) {
            return [
                'valid' => false,
                'message' => 'Эта подарочная карта была аннулирована',
            ];
        }
        if ($giftCard->status === GiftCard::STATUS_INACTIVE) {
            return [
                'valid' => false,
                'message' => 'Эта подарочная карта не активно',
            ];
        }

        if ($giftCard->balance <= 0) {
            return [
                'valid' => false,
                'message' => 'На этой подарочной карте недостаточно средств',
            ];
        }

        return [
            'valid' => true,
            'gift_card' => $giftCard,
            'balance' => $giftCard->balance,
            'message' => "Доступно к оплате: {$giftCard->balance} ₽",
        ];
    }

    /**
     * Возврат средств на карту
     */
    public function refund(GiftCard $giftCard, Order $order, float $amount): void
    {
        DB::beginTransaction();

        try {
            // Восстанавливаем баланс
            $giftCard->refund($amount);

            // Создаём транзакцию возврата
            GiftCardTransaction::createRefund($giftCard, $order, $amount);

            DB::commit();

            Log::info('Gift card refunded', [
                'gift_card_id' => $giftCard->id,
                'order_id' => $order->id,
                'amount' => $amount,
                'new_balance' => $giftCard->balance,
            ]);

        } catch (Exception $e) {
            DB::rollBack();

            Log::error('Failed to refund gift card', [
                'gift_card_id' => $giftCard->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /** Сколько с карты сейчас списано по этому заказу: списания минус возвраты. */
    public function heldForOrder(Order $order): float
    {
        $sums = GiftCardTransaction::query()
            ->where('order_id', $order->id)
            ->where('gift_card_id', $order->gift_card_id)
            ->whereIn('type', [GiftCardTransaction::TYPE_USAGE, GiftCardTransaction::TYPE_REFUND])
            ->selectRaw('type, SUM(amount) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        return round(
            (float) ($sums[GiftCardTransaction::TYPE_USAGE] ?? 0) - (float) ($sums[GiftCardTransaction::TYPE_REFUND] ?? 0),
            2
        );
    }

    /** Заказ отменён: вернуть на карту то, что с неё списано. Повторный вызов ничего не добавит. */
    public function releaseForOrder(Order $order): float
    {
        $held = $order->hasGiftCard() ? $this->heldForOrder($order) : 0.0;
        if ($held <= 0 || ! $order->giftCard) {
            return 0.0;
        }

        $this->refund($order->giftCard, $order, $held);

        return $held;
    }

    /** Хватит ли денег на карте, чтобы вернуть отменённый заказ в работу. */
    public function canHoldForOrder(Order $order): bool
    {
        $missing = $order->hasGiftCard() ? $this->missingForOrder($order) : 0.0;

        return $missing <= 0
            || ($order->giftCard?->isActive() && (float) $order->giftCard->balance >= $missing);
    }

    private function missingForOrder(Order $order): float
    {
        return round((float) $order->gift_card_amount - $this->heldForOrder($order), 2);
    }

    /**
     * Отменённый заказ вернули в работу (или оплатили уже после отмены): списать сертификат снова.
     *
     * @return bool false — на карте больше нет нужной суммы, заказ сертификатом не покрыт
     */
    public function holdForOrder(Order $order): bool
    {
        if (! $order->hasGiftCard()) {
            return true;
        }

        return DB::transaction(function () use ($order): bool {
            $card = GiftCard::query()->lockForUpdate()->find($order->gift_card_id);
            $missing = $this->missingForOrder($order);
            if ($missing <= 0) {
                return true;
            }
            if (! $card || ! $card->isActive() || (float) $card->balance < $missing) {
                return false;
            }

            $card->deduct($missing);
            GiftCardTransaction::createUsage($card, $order, $missing);

            return true;
        });
    }

    /**
     * Аннулирование карты
     */
    public function cancel(GiftCard $giftCard, ?string $reason = null): void
    {
        DB::beginTransaction();

        try {
            $giftCard->cancel();

            GiftCardTransaction::createCancellation($giftCard, $reason);

            DB::commit();

//            Log::info('Gift card cancelled', [
//                'gift_card_id' => $giftCard->id,
//                'reason' => $reason,
//            ]);

        } catch (Exception $e) {
            DB::rollBack();

            Log::error('Failed to cancel gift card', [
                'gift_card_id' => $giftCard->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Определение данных получателя
     */
    private function resolveRecipientData(Order $order, array $giftCardData): array
    {
        $recipientType = $giftCardData['recipient_type'] ?? 'self';

        if ($recipientType === 'self') {
            // Для гостевых заказов нет $order->client / profile —
            // тянем данные из самого order + связанного order_addresses.
            return [
                'name' => $order->client?->profile?->first_name
                    ?? $order->first_name
                    ?? $order->address?->recipient_first_name
                    ?? $giftCardData['sender_name']
                    ?? null,
                'email' => $order->client?->notificationEmail() ?? $order->email,
                'phone' => $order->client?->profile?->phone
                    ?? $order->phone
                    ?? $order->address?->recipient_phone,
            ];
        }

        return [
            'name' => $giftCardData['recipient_name'],
            'email' => $giftCardData['recipient_email'],
            'phone' => $giftCardData['recipient_phone'] ?? null,
        ];
    }

    /**
     * Определение времени отправки
     */
    private function resolveScheduledAt(array $giftCardData): ?string
    {
        $deliveryType = $giftCardData['delivery_type'] ?? 'immediate';

        if ($deliveryType === 'immediate') {
            return now();
        }

        try {
            $timezone = $giftCardData['timezone'] ?? config('app.timezone');

            // Вариант 1: Есть готовая дата в scheduled_at (приоритет)
            if (!empty($giftCardData['scheduled_at'])) {
                $date = \Carbon\Carbon::parse($giftCardData['scheduled_at']);
                return $date->format('Y-m-d H:i:s');
            }

            // Вариант 2: Есть scheduled_date
            if (!empty($giftCardData['scheduled_date'])) {
                $dateStr = $giftCardData['scheduled_date'];

                // Проверяем, это ISO-формат (содержит 'T') или простая дата
                if (str_contains($dateStr, 'T')) {
                    // Это ISO-дата: "2026-01-06T10:49:00.000Z"
                    // Извлекаем ТОЛЬКО дату (игнорируем время из ISO)
                    $date = \Carbon\Carbon::parse($dateStr);
                    $dateOnly = $date->format('Y-m-d'); // "2026-01-06"

                    // Берём время из scheduled_time
                    $timeStr = $giftCardData['scheduled_time'] ?? '12:00'; // "13:55"

                    // Создаём дату с нужным временем в указанной таймзоне
                    $finalDate = \Carbon\Carbon::createFromFormat(
                        'Y-m-d H:i',
                        "{$dateOnly} {$timeStr}",
                        $timezone // Europe/Moscow
                    );

                    return $finalDate->format('Y-m-d H:i:s');
                } else {
                    // Это простая дата: "2026-01-06"
                    $timeStr = $giftCardData['scheduled_time'] ?? '12:00';

                    $date = \Carbon\Carbon::createFromFormat(
                        'Y-m-d H:i',
                        "{$dateStr} {$timeStr}",
                        $timezone
                    );

                    return $date->format('Y-m-d H:i:s');
                }
            }

            return now();

        } catch (\Exception $e) {
            Log::warning('Failed to parse scheduled date', [
                'data' => $giftCardData,
                'error' => $e->getMessage(),
            ]);

            return now();
        }
    }

    /**
     * Поставить в очередь отправку подарочной карты (немедленно или по расписанию).
     * Извлечён из OrderController, чтобы переиспользовать в гостевом чекауте.
     */
    public function scheduleDelivery(GiftCard $giftCard, array $data): void
    {
        // Только электронные карты доставляются — пластиковые отправляются курьером.
        if ($giftCard->type !== GiftCard::TYPE_ELECTRONIC) {
            Log::info('Skipping delivery for non-electronic gift card', [
                'gift_card_id' => $giftCard->id,
                'type' => $giftCard->type,
            ]);

            return;
        }

        $deliveryType = $data['delivery_type'] ?? 'immediate';

        if ($deliveryType === 'immediate') {
            SendGiftCardJob::dispatch($giftCard->id);
            Log::info('Gift card scheduled for immediate delivery', ['gift_card_id' => $giftCard->id]);

            return;
        }

        if (empty($giftCard->scheduled_at)) {
            Log::warning('Scheduled delivery requested but no scheduled_at date', [
                'gift_card_id' => $giftCard->id,
            ]);
            SendGiftCardJob::dispatch($giftCard->id);

            return;
        }

        try {
            $tzCard = $giftCard->timezone ?: 'Europe/Moscow';
            $scheduledAt = Carbon::parse($giftCard->scheduled_at);
            $scheduledAtInCardTz = $scheduledAt->copy()->setTimezone($tzCard);
            $scheduledAtMsk = $tzCard === 'Europe/Moscow'
                ? $scheduledAtInCardTz
                : $scheduledAtInCardTz->copy()->setTimezone('Europe/Moscow');

            if ($scheduledAtMsk->copy()->utc()->isFuture()) {
                SendGiftCardJob::dispatch($giftCard->id)
                    ->delay($scheduledAtMsk->copy()->utc());

                Log::info('Gift card scheduled (MSK-based)', [
                    'gift_card_id' => $giftCard->id,
                    'card_tz' => $tzCard,
                    'scheduled_at_utc' => $scheduledAtMsk->copy()->utc()->toDateTimeString(),
                ]);
            } else {
                SendGiftCardJob::dispatch($giftCard->id);
                Log::warning('Scheduled date is in the past (MSK-based), sending immediately', [
                    'gift_card_id' => $giftCard->id,
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to parse scheduled_at, sending immediately', [
                'gift_card_id' => $giftCard->id,
                'scheduled_at' => $giftCard->scheduled_at,
                'error' => $e->getMessage(),
            ]);
            SendGiftCardJob::dispatch($giftCard->id);
        }
    }
}
