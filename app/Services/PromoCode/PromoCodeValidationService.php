<?php

namespace App\Services\PromoCode;

use App\Models\Client;
use App\Models\PromoCode;
use Illuminate\Support\Facades\Log;

class PromoCodeValidationService
{
    /**
     * Валидация промокода для клиента (или гостя)
     *
     * @param string $code Код промокода
     * @param Client|null $client Клиент. NULL для гостевого заказа — тогда
     *                            разрешены только публичные промокоды
     *                            (applies_to_all_clients=true без привязок).
     * @return array ['success' => bool, 'message' => string, 'promo_code' => PromoCode|null, 'code' => string|null]
     */
    public function validate(string $code, ?Client $client = null, bool $allowHidden = false): array
    {
        // 1. Поиск промокода
        $promoCodeResult = $this->findPromoCode($code);
        if (!$promoCodeResult['success']) {
            return $promoCodeResult;
        }

        $promoCode = $promoCodeResult['promo_code'];

        // 2. Проверка активности и сроков действия
        $availabilityCheck = $this->checkAvailability($promoCode);
        if (!$availabilityCheck['success']) {
            return $availabilityCheck;
        }

        // 3. Проверка доступности для клиента
        $clientCheck = $this->checkClientEligibility($promoCode, $client, $allowHidden);
        if (!$clientCheck['success']) {
            return $clientCheck;
        }

        // 4. «1 раз на пользователя»
        $onceCheck = $this->checkOncePerClient($promoCode, $client);
        if (!$onceCheck['success']) {
            return $onceCheck;
        }

        // 5. Проверка лимитов использования
        $limitsCheck = $this->checkUsageLimits($promoCode, $client);
        if (!$limitsCheck['success']) {
            return $limitsCheck;
        }

        // Все проверки пройдены
        return [
            'success' => true,
            'promo_code' => $promoCode,
            'message' => 'Промокод успешно применён',
        ];
    }

    /**
     * Поиск промокода в базе данных
     *
     * @param string $code Код промокода
     * @return array
     */
    private function findPromoCode(string $code): array
    {
        $promoCode = PromoCode::where('code', $code)->first();

        if (!$promoCode) {
            Log::warning('Promo code not found', ['code' => $code]);

            return [
                'success' => false,
                'message' => 'Промокод не найден',
                'code' => 'PROMO_NOT_FOUND',
                'promo_code' => null,
            ];
        }

        return [
            'success' => true,
            'promo_code' => $promoCode,
        ];
    }

    /**
     * Проверка активности промокода и сроков действия
     *
     * @param PromoCode $promoCode Промокод
     * @return array
     */
    private function checkAvailability(PromoCode $promoCode): array
    {
        // Проверка активности
        if (!$promoCode->is_active) {
            Log::info('Promo code is inactive', ['code' => $promoCode->code]);

            return [
                'success' => false,
                'message' => 'Промокод неактивен',
                'code' => 'PROMO_INACTIVE',
            ];
        }

        $now = now();

        // Проверка срока начала действия
        if ($promoCode->starts_at && $promoCode->starts_at->isFuture()) {
            Log::info('Promo code not started yet', [
                'code' => $promoCode->code,
                'starts_at' => $promoCode->starts_at
            ]);

            return [
                'success' => false,
                'message' => 'Промокод ещё не активен. Начало действия: ' . $promoCode->starts_at->format('d.m.Y H:i'),
                'code' => 'PROMO_NOT_STARTED',
                'starts_at' => $promoCode->starts_at->format('Y-m-d H:i:s'),
            ];
        }

        // Проверка срока окончания действия
        if ($promoCode->expires_at && $promoCode->expires_at->isPast()) {
            Log::info('Promo code expired', [
                'code' => $promoCode->code,
                'expires_at' => $promoCode->expires_at
            ]);

            return [
                'success' => false,
                'message' => 'Срок действия промокода истёк ' . $promoCode->expires_at->format('d.m.Y H:i'),
                'code' => 'PROMO_EXPIRED',
                'expired_at' => $promoCode->expires_at->format('Y-m-d H:i:s'),
            ];
        }

        return ['success' => true];
    }

    /**
     * Проверка доступности промокода для конкретного клиента
     *
     * @param PromoCode $promoCode Промокод
     * @param Client|null $client Клиент или NULL для гостя
     * @return array
     */
    private function checkClientEligibility(PromoCode $promoCode, ?Client $client, bool $allowHidden = false): array
    {
        // Сертификат «Красного конверта» — общий код: без привязки к клиенту (её создаёт выдача подарка) он не
        // должен работать ни у кого, иначе до первой выдачи его мог бы применить любой авторизованный покупатель.
        // Как и личные промокоды, менеджер добавляет его только заказу того клиента, кому он выдан (привязку клиента
        // к промокоду можно создать в админке).
        if ($promoCode->isRedEnvelope()) {
            if ($client === null) {
                return [
                    'success' => false,
                    'message' => 'Этот промокод доступен только зарегистрированным клиентам. Войдите в аккаунт, на почту которого пришёл сертификат.',
                    'code' => 'PROMO_REQUIRES_AUTH',
                ];
            }
            if (! $promoCode->isLinkedToClient($client->id)) {
                return [
                    'success' => false,
                    'message' => 'Этот промокод недоступен для вашего аккаунта',
                    'code' => 'PROMO_NOT_FOR_CLIENT',
                ];
            }
        }

        $customerType = $client ? PromoCode::CUSTOMER_TYPE_AUTHORIZED : PromoCode::CUSTOMER_TYPE_GUEST;
        // Скрытый промокод не виден аудитории сайта, но менеджер может применить
        // его в заказе ($allowHidden — только для админских вызовов).
        $hiddenForManager = $allowHidden && $promoCode->customer_type === PromoCode::CUSTOMER_TYPE_HIDDEN;
        if (! $hiddenForManager && ! $promoCode->isAvailableForCustomerType($customerType)) {
            return [
                'success' => false,
                'message' => $client
                    ? 'Этот промокод доступен только гостевым покупателям'
                    : 'Этот промокод доступен только авторизованным покупателям',
                'code' => $client ? 'PROMO_ONLY_FOR_GUESTS' : 'PROMO_REQUIRES_AUTH',
            ];
        }

        // Промокод, привязанный к сегменту, доступен только клиентам из этого сегмента — даже если у него
        // включено «Ко всем клиентам». Менеджер ($allowHidden — только админские вызовы) может добавить
        // такой промокод в заказ вручную.
        if (! $allowHidden && ! $promoCode->isOpenToClientBySegments($client?->id)) {
            Log::info('Promo code is limited to a segment', [
                'code' => $promoCode->code,
                'client_id' => $client?->id,
            ]);

            return $client === null
                ? [
                    'success' => false,
                    'message' => 'Этот промокод доступен только зарегистрированным клиентам. Войдите в аккаунт или используйте публичный промокод.',
                    'code' => 'PROMO_REQUIRES_AUTH',
                ]
                : [
                    'success' => false,
                    'message' => 'Этот промокод недоступен для вашего аккаунта',
                    'code' => 'PROMO_NOT_FOR_CLIENT',
                ];
        }

        // Если промокод доступен всем клиентам — разрешаем и гостям тоже.
        if ($promoCode->applies_to_all_clients) {
            return ['success' => true];
        }

        // Гость не может использовать персональные промокоды: проверить
        // привязку по client_id физически некуда. Сообщение объясняет, что
        // авторизация нужна именно для этого кода, а не вообще для заказа.
        if ($client === null) {
            Log::info('Guest tried to use personal promo code', [
                'code' => $promoCode->code,
            ]);

            return [
                'success' => false,
                'message' => 'Этот промокод доступен только зарегистрированным клиентам. Войдите в аккаунт или используйте публичный промокод.',
                'code' => 'PROMO_REQUIRES_AUTH',
            ];
        }

        // Проверяем, есть ли привязка к конкретным клиентам
        $hasClientRestrictions = $promoCode->clients()->exists();

        if ($hasClientRestrictions) {
            $isEligible = $promoCode->clients()
                ->where('client_id', $client->id)
                ->exists();

            if (!$isEligible) {
                Log::warning('Promo code not available for client', [
                    'code' => $promoCode->code,
                    'client_id' => $client->id
                ]);

                return [
                    'success' => false,
                    'message' => 'Этот промокод недоступен для вашего аккаунта',
                    'code' => 'PROMO_NOT_FOR_CLIENT',
                ];
            }
        }

        return ['success' => true];
    }

    /**
     * Опция промокода «1 раз на пользователя»: применить код можно только после входа в аккаунт, в котором есть
     * почта, и только если с этой почтой его ещё не использовали. Отменённый заказ использование возвращает.
     *
     * @param int|null $exceptOrderId заказ, который не считается (код повторно проверяют для него же)
     */
    public function checkOncePerClient(PromoCode $promoCode, ?Client $client, ?int $exceptOrderId = null): array
    {
        if (! $promoCode->once_per_client) {
            return ['success' => true];
        }

        if ($client === null) {
            return [
                'success' => false,
                'message' => 'Этот промокод можно использовать один раз. Войдите в аккаунт, чтобы его применить.',
                'code' => 'PROMO_REQUIRES_AUTH',
            ];
        }

        if (trim((string) $client->email) === '') {
            return [
                'success' => false,
                'message' => 'Чтобы применить этот промокод, в аккаунте должна быть указана почта.',
                'code' => 'PROMO_REQUIRES_EMAIL',
            ];
        }

        $used = $promoCode->usages()
            ->byPerson($client)
            ->when($exceptOrderId, fn ($query) => $query->where('order_id', '!=', $exceptOrderId))
            ->exists();

        return $used
            ? [
                'success' => false,
                'message' => 'Промокод уже использован: он действует один раз на одного пользователя.',
                'code' => 'PROMO_ALREADY_USED',
            ]
            : ['success' => true];
    }

    /**
     * Проверка лимитов использования промокода
     *
     * @param PromoCode $promoCode Промокод
     * @param Client|null $client Клиент или NULL для гостя
     * @return array
     */
    private function checkUsageLimits(PromoCode $promoCode, ?Client $client): array
    {
        // Проверка общего лимита использований
        if ($promoCode->max_uses && $promoCode->times_uses >= $promoCode->max_uses) {
            Log::info('Promo code usage limit reached', [
                'code' => $promoCode->code,
                'max_uses' => $promoCode->max_uses,
                'times_uses' => $promoCode->times_uses
            ]);

            return [
                'success' => false,
                'message' => 'Лимит использований промокода исчерпан',
                'code' => 'PROMO_USAGE_LIMIT_REACHED',
                'max_uses' => $promoCode->max_uses,
                'times_uses' => $promoCode->times_uses,
            ];
        }

        // Проверка использования конкретным клиентом. Для гостя пропускаем —
        // невозможно сопоставить с прошлыми использованиями без аккаунта.
        // Защиту от спама обеспечивает rate-limit на endpoint + max_uses.
        if ($client !== null) {
            $clientUsage = $promoCode->usages()
                ->where('client_id', $client->id)
                ->exists();

            if ($clientUsage) {
                Log::info('Client already used promo code', [
                    'code' => $promoCode->code,
                    'client_id' => $client->id
                ]);

                return [
                    'success' => false,
                    'message' => 'Вы уже использовали этот промокод',
                    'code' => 'PROMO_ALREADY_USED',
                ];
            }
        }

        return ['success' => true];
    }

    /**
     * Получить детальную информацию о промокоде
     *
     * @param PromoCode $promoCode Промокод
     * @return array Детальная информация
     */
    public function getPromoCodeDetails(PromoCode $promoCode): array
    {
        $remainingUses = null;
        if ($promoCode->max_uses) {
            $remainingUses = max(0, $promoCode->max_uses - $promoCode->times_uses);
        }

        return [
            'id' => $promoCode->id,
            'code' => $promoCode->code,
            'description' => $promoCode->description,
            'image' => $promoCode->image_url,

            // Информация о скидке
            'discount_type' => $promoCode->discount_type,
            'discount_amount' => $promoCode->discount_amount,
            'discount_behavior' => $promoCode->discount_behavior,

            // Применимость
            'type' => $promoCode->type,
            'applies_to_all_products' => $promoCode->applies_to_all_products,
            'applies_to_all_clients' => $promoCode->applies_to_all_clients,
            'customer_type' => $promoCode->customer_type ?? PromoCode::CUSTOMER_TYPE_ALL,

            // Даты
            'starts_at' => $promoCode->starts_at?->format('Y-m-d H:i:s'),
            'expires_at' => $promoCode->expires_at?->format('Y-m-d H:i:s'),
            'is_active' => $promoCode->is_active,

            // Статистика использования
            'max_uses' => $promoCode->max_uses,
            'times_uses' => $promoCode->times_uses,
            'remaining_uses' => $remainingUses,
            'usage_percentage' => $promoCode->max_uses
                ? round(($promoCode->times_uses / $promoCode->max_uses) * 100, 2)
                : 0,
        ];
    }

    /**
     * Проверить, доступен ли промокод для конкретных товаров
     *
     * @param PromoCode $promoCode Промокод
     * @param array $productIds Массив ID товаров
     * @return array ['applicable' => array, 'not_applicable' => array]
     */
    public function checkProductApplicability(PromoCode $promoCode, array $productIds): array
    {
        $applicable = [];
        $notApplicable = [];

        // Если промокод применяется ко всем товарам
        if ($promoCode->type === 'all' || $promoCode->applies_to_all_products) {
            return [
                'applicable' => $productIds,
                'not_applicable' => [],
            ];
        }

        // Если промокод для конкретных товаров
        if ($promoCode->type === 'specific') {
            $allowedProductIds = $promoCode->products()->pluck('product_id')->toArray();

            foreach ($productIds as $productId) {
                if (in_array($productId, $allowedProductIds)) {
                    $applicable[] = $productId;
                } else {
                    $notApplicable[] = $productId;
                }
            }
        }

        return [
            'applicable' => $applicable,
            'not_applicable' => $notApplicable,
        ];
    }

    /**
     * Проверить минимальную сумму заказа промокода (promo_codes.min_order_amount).
     *
     * @param PromoCode $promoCode Промокод
     * @param float $itemsAmount Товары заказа после товарных скидок, до этого промокода, без доставки
     * @return array
     */
    public function checkMinimumOrderAmount(PromoCode $promoCode, float $itemsAmount): array
    {
        $shortfall = $promoCode->minOrderShortfall($itemsAmount);
        if ($shortfall <= 0) {
            return ['success' => true];
        }

        $required = (float) $promoCode->min_order_amount;

        return [
            'success' => false,
            'message' => 'Промокод действует на заказ от '.self::money($required).': добавьте товаров ещё на '.self::money($shortfall),
            'code' => 'MIN_ORDER_AMOUNT_NOT_MET',
            'required_amount' => $required,
            'current_amount' => round($itemsAmount, 2),
            'difference' => $shortfall,
        ];
    }

    /**
     * Сумма товаров проверенных позиций заказа до промокода: цена после товарной скидки × количество,
     * без позиций «Подарочный сертификат» (в «заказ от N ₽» они не входят).
     *
     * @param  array<int, array<string, mixed>>  $validatedItems  результат OrderValidationService::validateOrderItems()['validated_items']
     */
    public function itemsAmountBeforePromo(array $validatedItems): float
    {
        $giftCardIds = \App\Models\Product::query()
            ->whereIn('id', collect($validatedItems)->pluck('product_id')->filter()->unique())
            ->where('name', PromoCode::GIFT_CARD_PRODUCT_NAME)
            ->pluck('id')
            ->all();

        $total = 0.0;
        foreach ($validatedItems as $item) {
            if (in_array($item['product_id'] ?? null, $giftCardIds, true)) {
                continue;
            }
            $total += (float) ($item['price_after_discount'] ?? $item['final_price'] ?? 0) * (int) ($item['quantity'] ?? 1);
        }

        return round($total, 2);
    }

    /** «3 000 ₽» */
    private static function money(float $amount): string
    {
        $decimals = abs($amount - round($amount)) < 0.005 ? 0 : 2;

        return number_format($amount, $decimals, ',', ' ').' ₽';
    }

    /**
     * Логирование использования промокода
     *
     * @param PromoCode $promoCode Промокод
     * @param Client|null $client Клиент или NULL для гостя
     * @param array $context Дополнительный контекст
     * @return void
     */
    public function logPromoCodeUsage(PromoCode $promoCode, ?Client $client, array $context = []): void
    {
        Log::info('Promo code applied successfully', [
            'promo_code_id' => $promoCode->id,
            'code' => $promoCode->code,
            'client_id' => $client?->id,
            'client_email' => $client?->email,
            'is_guest' => $client === null,
            'discount_type' => $promoCode->discount_type,
            'discount_amount' => $promoCode->discount_amount,
            'discount_behavior' => $promoCode->discount_behavior,
            ...$context
        ]);
    }
}
