<?php

namespace App\Services\PromoCode;

use App\Models\Client;
use App\Models\Discountable;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PromoCode;
use App\Services\Promotion\TieredDiscountService;
use App\Traits\ProductsTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PromoCodeService
{
    use ProductsTrait;
    public function validatePromo(Request $request): array
    {
        $code = $request->get('code');
        $clientId = $request->get('client_id');
        $productIds = $request->get('product_ids') ?? [];
        // Если передан order_id — исключаем его из проверки usages
        // (повторное применение купона к тому же заказу не должно блокироваться).
        $excludeOrderId = $request->get('order_id') ? (int) $request->get('order_id') : null;

        $client = $this->resolveClient($request, $clientId);
        if ($client instanceof \Illuminate\Http\JsonResponse) {
            return ['error' => $client];
        }

        $promoCode = PromoCode::where('code', $code)
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->first();

        if (!$promoCode) {
            return ['error' => response()->json(['message' => 'Промокод не найден или истёк'], 404)];
        }

        // Дата начала: корзина проверяла только окончание, и сертификат, который начинает действовать позже,
        // показывал скидку в корзине, а на оформлении получал отказ (чекаут начало проверяет).
        if ($promoCode->starts_at && $promoCode->starts_at->isFuture()) {
            return ['error' => response()->json([
                'message' => 'Промокод начнёт действовать '.$promoCode->starts_at
                    ->format($promoCode->starts_at->format('H:i') === '00:00' ? 'd.m.Y' : 'd.m.Y в H:i (МСК)'),
                'code' => 'PROMO_NOT_STARTED',
                'starts_at' => $promoCode->starts_at->format('Y-m-d H:i:s'),
            ], 400)];
        }

        $customerType = $client ? PromoCode::CUSTOMER_TYPE_AUTHORIZED : PromoCode::CUSTOMER_TYPE_GUEST;
        // Скрытые промокоды может применять только менеджер (пользователь админки),
        // покупатель сайта — нет.
        $isManager = $request->user('sanctum') instanceof \App\Models\User;
        $hiddenForManager = $isManager && $promoCode->customer_type === PromoCode::CUSTOMER_TYPE_HIDDEN;

        // Промокод, привязанный к сегменту, доступен только клиентам из активного сегмента. Менеджер
        // (предпросмотр и ручное добавление в заказ) ограничение не проходит.
        if (! $isManager && ! $promoCode->isOpenToClientBySegments($client?->id)) {
            return ['error' => response()->json([
                'message' => $client
                    ? 'Этот промокод недоступен для вашего аккаунта'
                    : 'Этот промокод доступен только зарегистрированным клиентам. Войдите в аккаунт или используйте публичный промокод.',
                'code' => $client ? 'PROMO_NOT_FOR_CLIENT' : 'PROMO_REQUIRES_AUTH',
            ], 400)];
        }
        if (! $hiddenForManager && ! $promoCode->isAvailableForCustomerType($customerType)) {
            return ['error' => response()->json([
                'message' => $client
                    ? 'Этот промокод доступен только гостевым покупателям'
                    : 'Этот промокод доступен только авторизованным покупателям',
                'code' => $client ? 'PROMO_ONLY_FOR_GUESTS' : 'PROMO_REQUIRES_AUTH',
            ], 400)];
        }

        // «1 раз на пользователя»: гостю нужен вход, повтор ищем по почте. Менеджеру без выбранного клиента
        // «войдите в аккаунт» не подходит.
        $once = app(PromoCodeValidationService::class)->checkOncePerClient($promoCode, $client, $excludeOrderId);
        if (! $once['success']) {
            if ($isManager && ! $client) {
                $once = [
                    'success' => false,
                    'message' => 'Этот промокод действует один раз на пользователя — выберите клиента в заказе.',
                    'code' => 'PROMO_REQUIRES_CLIENT',
                ];
            }

            return ['error' => response()->json($once, 400)];
        }

        // Админ открыл предпросмотр без выбранного клиента: разрешаем только публичные купоны.
        if (!$client) {
            if ($promoCode->isRedEnvelope() || !$promoCode->applies_to_all_clients) {
                return ['error' => response()->json([
                    'message' => 'Этот промокод доступен только конкретным клиентам — выберите клиента в заказе.',
                    'code' => 'PROMO_REQUIRES_CLIENT',
                ], 400)];
            }
        } else {
            if (!$this->isAvailableForClient($promoCode, $client->id)) {
                return ['error' => response()->json(['message' => 'Промокод недоступен этому клиенту'], 400)];
            }

            $usagesQuery = $promoCode->usages()->where('client_id', $client->id);
            if ($excludeOrderId) {
                $usagesQuery->where('order_id', '!=', $excludeOrderId);
            }
            if ($usagesQuery->exists()) {
                return ['error' => response()->json(['message' => 'Этот клиент уже использовал данный промокод'], 400)];
            }
        }

        if ($promoCode->max_uses && $promoCode->times_used >= $promoCode->max_uses) {
            return ['error' => response()->json(['message' => 'Лимит использований промокода исчерпан'], 400)];
        }


        if (empty($productIds) && $promoCode->type === 'specific') {
            return ['error' => response()->json([
                'message' => 'Промокод предназначен для конкретных товаров',
                'promo_code' => $promoCode,
            ], 400)];
        }

        $notApplicable = [];
        $applicable = [];


        foreach ($productIds as $productId => $variantIds) {
            $variantIds = is_array($variantIds) ? $variantIds : [$variantIds];

            foreach ($variantIds as $variantId) {
                $variantId = $variantId ?: null;

                if ($this->isAvailableForProduct($promoCode, $productId, $variantId)) {

                    $applicable[] = [
                        'product_id' => (int)$productId,
                        'variant_id' => $variantId ? (int)$variantId : null,
                    ];

                } else {
                    $notApplicable[] = [
                        'product_id' => (int)$productId,
                        'variant_id' => $variantId ? (int)$variantId : null,
                    ];
                }
            }
        }


        if (empty($applicable)) {
            return ['error' => response()->json([
                'message' => 'Промокод не применяется ни к одному из выбранных товаров',
                'not_applicable_products' => $notApplicable,
                'promo_code' => $promoCode,
            ], 400)];
        }



        // Ступенчатая акция считается по всей корзине: и по товарам с промокодом, и без него.
        $quantities = (array) $request->get('quantities', []);
        $tiers = app(TieredDiscountService::class)->evaluate(
            array_map(fn (array $row) => $row + [
                'quantity' => $this->cartQuantity($quantities, $row['product_id'], $row['variant_id']),
            ], array_merge($applicable, $notApplicable)),
            $client?->id,
            true
        );
        $applicableTiers = [];
        $notApplicableTiers = [];
        foreach ($tiers['lines'] as $index => $line) {
            if ($index < count($applicable)) {
                $applicableTiers[$index] = $line;
            } else {
                $notApplicableTiers[$index - count($applicable)] = $line;
            }
        }

        $applicableWithPrices = $this->calculateProductsPrices($applicable, $promoCode, $customerType, $applicableTiers);

        // Фиксированный промокод — скидка на весь заказ: номинал делится между позициями
        // пропорционально стоимости (нужны количества: quantities[productId][variantId|0]).
        if ($promoCode->discount_type === 'fixed') {
            $applicableWithPrices = $this->allocateFixedPromoAcrossCart(
                $applicableWithPrices,
                $promoCode,
                (array) $request->get('quantities', [])
            );
        }
        $notApplicableWithPrices = $this->calculateProductsPrices($notApplicable, null, $customerType, $notApplicableTiers);

        // Минимальная сумма заказа промокода (сертификат «Красного конверта» — от 3 000 ₽): считается по всей
        // корзине, а не только по товарам, к которым применим код; цены — после товарных скидок, до промокода.
        if ((float) $promoCode->min_order_amount > 0) {
            $minimum = app(PromoCodeValidationService::class)->checkMinimumOrderAmount(
                $promoCode,
                $this->cartItemsAmount(
                    array_merge($applicableWithPrices, $notApplicableWithPrices),
                    (array) $request->get('quantities', [])
                )
            );
            if (! $minimum['success']) {
                return ['error' => response()->json($minimum, 400)];
            }
        }


        if (!empty($notApplicable)) {
            return [
                'success' => true,
                'message' => 'Промокод применён не ко всем товарам',
                'promo_code' => [
                    'id' => $promoCode->id,
                    'code' => $promoCode->code,
                    'discount_type' => $promoCode->discount_type,
                    'discount_amount' => $promoCode->discount_amount,
                    'discount_behavior' => $promoCode->discount_behavior,
                    'description' => $promoCode->description,
                    'customer_type' => $promoCode->customer_type ?? PromoCode::CUSTOMER_TYPE_ALL,
                ],
                'applicable_products' => $applicableWithPrices,
                'not_applicable_products' => $notApplicableWithPrices,
                'tiered_promotions' => $tiers['promotions'],
            ];
        }

        return [
            'success' => true,
            'message' => 'Промокод применён ко всем выбранным товарам',
            'promo_code' => [
                'id' => $promoCode->id,
                'code' => $promoCode->code,
                'discount_type' => $promoCode->discount_type,
                'discount_amount' => $promoCode->discount_amount,
                'discount_behavior' => $promoCode->discount_behavior,
                'description' => $promoCode->description,
                'customer_type' => $promoCode->customer_type ?? PromoCode::CUSTOMER_TYPE_ALL,
            ],
            'applicable_products' => $applicableWithPrices,
            'tiered_promotions' => $tiers['promotions'],
        ];



//        if (!empty($notApplicable)) {
//
//            return [
//                'success' => true,
//                'message' => 'Промокод применён не ко всем товарам',
//                'promo_code' => $promoCode,
//                'applicable_products' => $applicable,
//                'not_applicable_products' => $notApplicable,
//            ];
//        }
//
//        return [
//            'success' => true,
//            'message' => 'Промокод применён ко всем выбранным товарам',
//            'promo_code' => $promoCode,
//            'applicable_products' => $applicable,
//        ];
    }



    /**
     * Рассчитать цены для списка продуктов с учетом скидок и промокода
     */
    /**
     * Пересчитать цены с фиксированным промокодом так, чтобы суммарная скидка по
     * корзине равнялась номиналу (а не номиналу на каждую позицию).
     *
     * @param  array  $rows        результат calculateProductsPrices()
     * @param  array  $quantities  quantities[productId][variantId|0] => количество (по умолчанию 1)
     */
    private function allocateFixedPromoAcrossCart(array $rows, PromoCode $promoCode, array $quantities): array
    {
        $lines = [];
        foreach ($rows as $i => $row) {
            if (empty($row['promo_code_applied']) || empty($row['promo_code_info'])) {
                continue;
            }

            $variantKey = $row['variant_id'] ?: 0;
            $qty = $quantities[$row['product_id']][$variantKey] ?? $quantities[$row['product_id']][(string) $variantKey] ?? 1;
            $lines[$i] = [
                'base_unit' => (float) $row['final_price'] + (float) ($row['promo_code_info']['promo_discount'] ?? 0),
                'quantity'  => max(1, (int) $qty),
            ];
        }

        foreach ($promoCode->allocateFixedDiscount($lines) as $i => $unitDiscount) {
            $base = $lines[$i]['base_unit'];
            $newFinal = round($base - $unitDiscount, 2);

            $rows[$i]['final_price'] = $newFinal;
            $rows[$i]['promo_code_info']['promo_discount'] = $unitDiscount;
            $rows[$i]['promo_code_info']['price_with_promo'] = $newFinal;
            $rows[$i]['promo_code_applied'] = $unitDiscount > 0;
            $rows[$i]['savings'] = $this->calculateSavings(
                $rows[$i]['original_price'],
                $rows[$i]['price_after_discount'],
                $newFinal,
                $rows[$i]['discount'],
                $rows[$i]['promo_code_info']
            );
        }

        return $rows;
    }

    /** Количество позиции из quantities[productId][variantId|0] (по умолчанию 1). */
    private function cartQuantity(array $quantities, int $productId, ?int $variantId): int
    {
        return max(1, (int) ($quantities[$productId][$variantId ?: 0] ?? 1));
    }

    /**
     * Сумма товаров корзины после товарных скидок, до промокода (позиции «Подарочный сертификат» не считаются).
     *
     * @param  array  $rows        строки calculateProductsPrices()
     * @param  array  $quantities  quantities[productId][variantId|0] => количество (по умолчанию 1)
     */
    private function cartItemsAmount(array $rows, array $quantities): float
    {
        $total = 0.0;
        foreach ($rows as $row) {
            if (($row['name'] ?? null) === PromoCode::GIFT_CARD_PRODUCT_NAME) {
                continue;
            }
            $variantKey = $row['variant_id'] ?: 0;
            $qty = $quantities[$row['product_id']][$variantKey] ?? $quantities[$row['product_id']][(string) $variantKey] ?? 1;
            $total += (float) $row['price_after_discount'] * max(1, (int) $qty);
        }

        return round($total, 2);
    }

    private function calculateProductsPrices(
        array $products,
        ?PromoCode $promoCode = null,
        ?string $customerType = null,
        array $tierLines = []
    ): array
    {
        $result = [];

        foreach ($products as $index => $item) {
            $productId = $item['product_id'];
            $variantId = $item['variant_id'] ?? null;

            // Загружаем продукт или вариант
            if ($variantId) {
                $model = ProductVariant::with('product')->find($variantId);
                $isVariant = true;
            } else {
                $model = Product::find($productId);
                $isVariant = false;
            }

            if (!$model) {
                continue;
            }

            // Сохраняем исходные данные
            $originalPrice = $model->price;
            $originalOldPrice = $model->old_price;

            // Шаг 1: Применяем обычную скидку продукта
            $this->applyDiscountToProduct($model, $customerType);

            // Шаг 1.5: ступенчатая акция — от цены после скидки товара
            $tierPercent = (float) ($tierLines[$index]['percent'] ?? 0);
            $tierDiscount = TieredDiscountService::unitDiscount((float) $model->price, $tierPercent);
            if ($tierDiscount > 0) {
                $model->old_price = max((float) $model->old_price, (float) $model->price);
                $model->price = round((float) $model->price - $tierDiscount, 2);
            }

            $priceAfterDiscount = $model->price;
            $discountInfo = [
                'has_discount' => $model->discount_id !== null || ($model->old_price && $model->old_price > $model->price),
                'discount_id' => $model->discount_id ?? null,
                'discount_percentage' => $model->discount_percentage ?? null,
                'total_discount' => $model->total_discount ?? null,
            ];

            // Шаг 2: Применяем промокод, если есть
            $promoInfo = null;
            if ($promoCode) {
                $this->applyPromoCodeToProduct($model, $promoCode);

                if ($model->promo_code_applicable ?? false) {
                    $promoInfo = [
                        'promo_code_id' => $model->promo_code_id ?? null,
                        'promo_discount' => $model->promo_code_discount ?? 0,
                        'price_with_promo' => $model->price_with_promo ?? $priceAfterDiscount,
                        'behavior' => $promoCode->discount_behavior,
                        'original_discount_replaced' => $model->original_discount_replaced ?? false,
                        'price_before_promo' => $model->price_before_promo ?? null,
                    ];
                }
            }

            // Формируем результат
            $productData = [
                'product_id' => $productId,
                'variant_id' => $variantId,
                'name' => $model->name,
                'is_variant' => $isVariant,

                // Цены
                'original_price' => (float)$originalPrice,
                'old_price' => $model->old_price ? (float)$model->old_price : null,
                'price_after_discount' => (float)$priceAfterDiscount,
                'final_price' => $promoInfo ? (float)$promoInfo['price_with_promo'] : (float)$priceAfterDiscount,

                // Ступенчатая акция (уже учтена в price_after_discount), за штуку
                'tier_discount' => $tierDiscount,
                'tier_discount_percent' => $tierDiscount > 0 ? $tierPercent : null,

                // Информация о скидке продукта
                'discount' => $discountInfo,

                // Информация о промокоде
                'promo_code_applied' => $promoInfo !== null,
                'promo_code_info' => $promoInfo,

                // Расчет экономии
                'savings' => $this->calculateSavings(
                    $originalPrice,
                    $priceAfterDiscount,
                    $promoInfo ? $promoInfo['price_with_promo'] : $priceAfterDiscount,
                    $discountInfo,
                    $promoInfo
                ),
            ];

            $result[] = $productData;
        }

        return $result;
    }

    /**
     * Рассчитать общую экономию
     */
    private function calculateSavings(
        float $originalPrice,
        float $priceAfterDiscount,
        float $finalPrice,
        array $discountInfo,
        ?array $promoInfo
    ): array {
        $totalSavings = $originalPrice - $finalPrice;
        $discountSavings = $discountInfo['total_discount'] ?? 0;
        $promoSavings = $promoInfo['promo_discount'] ?? 0;

        // Рассчитываем процент общей экономии
        $savingsPercentage = $originalPrice > 0
            ? round(($totalSavings / $originalPrice) * 100, 2)
            : 0;

        return [
            'total_savings' => round($totalSavings, 2),
            'discount_savings' => round($discountSavings, 2),
            'promo_savings' => round($promoSavings, 2),
            'savings_percentage' => $savingsPercentage,
        ];
    }


    private function isAvailableForProduct(PromoCode $promoCode, ?int $productId, ?int $variantId = null): bool
    {
        if ($promoCode->excludesProduct($productId)) {
            return false;
        }

        if ($promoCode->type === 'all' || $promoCode->applies_to_all_products) {
            return true;
        }

        if ($promoCode->type === 'specific') {
            if (!$productId) {
                return false;
            }

            // Если у продукта есть вариант — проверяем и его
            $query = $promoCode->products()->where('product_id', $productId);

            if ($variantId) {
                $query->where(function ($q) use ($variantId) {
                    $q->whereNull('product_variant_id')
                        ->orWhere('product_variant_id', $variantId);
                });
            }

            return $query->exists();
        }

        return false;
    }


    /**
     * Проверяет, доступен ли промокод конкретному клиенту.
     *
     * Если у купона нет ни флага applies_to_all_clients, ни привязок в promo_code_clients —
     * считаем его публичным (это безопасный default, иначе купон становится никому недоступен).
     */
    private function isAvailableForClient(PromoCode $promoCode, int $clientId): bool
    {
        // Сертификат «Красного конверта»: только тому, кому его выдали. Без привязки (её создаёт выдача подарка)
        // он не должен работать ни у кого, в том числе в предпросмотре менеджера.
        if ($promoCode->isRedEnvelope()) {
            return $promoCode->isLinkedToClient($clientId);
        }

        if ($promoCode->applies_to_all_clients) {
            return true;
        }

        if ($promoCode->clients()->exists()) {
            return $promoCode->clients()->where('client_id', $clientId)->exists();
        }

        // Нет ни флага, ни привязок — трактуем как «для всех».
        return true;
    }

    /**
     * Определяет клиента на основе client_id или текущего авторизованного пользователя.
     *
     * Если запрос приходит от админа (User) без client_id — возвращаем null,
     * чтобы validatePromo мог проверить публичные (applies_to_all_clients=true) купоны.
     */
    private function resolveClient(Request $request, ?int $clientId)
    {
        // Маршрут публичный: токен читаем явно. Нет токена — гость.
        $user = $request->user('sanctum');

        // Клиента из параметра client_id берём только у менеджера (предпросмотр в админке). Покупатель или
        // гость подставить чужой номер не может: иначе промокод сегмента проверялся бы за другого человека.
        if ($clientId && $user instanceof \App\Models\User) {
            return Client::find($clientId);
        }

        if ($user instanceof Client) {
            return $user;
        }

        return null;
    }
}
