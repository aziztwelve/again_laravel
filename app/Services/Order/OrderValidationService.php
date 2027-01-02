<?php

namespace App\Services\Order;

use App\Models\Client;
use App\Models\Discount;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PromoCode;
use App\Models\Promotion;
use App\Services\Promotion\PromotionService;
use App\Services\Promotion\TieredDiscountService;
use App\Traits\ProductsTrait;
use Illuminate\Support\Facades\Log;

class OrderValidationService
{
    use ProductsTrait;

    public function __construct(
        protected PromotionService $promotionService,
        protected TieredDiscountService $tieredDiscountService
    ) {}

    public function validateOrderItems(
        array $items,
        ?PromoCode $promoCode = null,
        ?int $promotionId = null,
        ?Client $client = null
    ): array
    {
        //        Log::info('=== START ORDER VALIDATION ===');
        //        Log::info('Items count: ' . count($items));
        //        Log::info('PromoCode: ' . ($promoCode ? $promoCode->code : 'null'));

        $errors = [];
        $validatedItems = [];

        // Проверка совместимости акции и промокода
        if ($promotionId && $promoCode) {
            $promotion = Promotion::find($promotionId);

            if ($promotion && ! $promotion->allowsPromoCodes()) {
                return [
                    'valid' => false,
                    'errors' => [[
                        'message' => 'Промокоды не могут быть использованы с этой акцией. Выберите либо подарок, либо промокод.',
                        'code' => 'PROMO_CODE_NOT_ALLOWED_WITH_PROMOTION',
                    ]],
                    'validated_items' => [],
                ];
            }
        }

        // Ступенчатая скидка зависит от количества товаров во всей корзине, поэтому считается до позиций.
        $tierLines = $this->tieredDiscountService->evaluate($items, $client?->id, $promoCode !== null)['lines'];

        // Фиксированный промокод — скидка на весь заказ, а не на каждую позицию:
        // доли позиций считаем заранее по всей корзине.
        $fixedPromoDiscounts = $promoCode ? $this->fixedPromoUnitDiscounts($items, $promoCode, $client, $tierLines) : [];

        foreach ($items as $index => $item) {
            //            Log::info("Validating item #{$index}", [
            //                'product_id' => $item['product_id'] ?? null,
            //                'variant_id' => $item['product_variant_id'] ?? null,
            //                'price' => $item['price'] ?? null,
            //            ]);

            try {
                $result = $this->validateSingleItem($item, $index, $promoCode, $client, $fixedPromoDiscounts[$index] ?? null, $tierLines[$index] ?? null);

                if ($result['error']) {
                    Log::warning("Item #{$index} validation failed", $result['error']);
                    $errors[] = $result['error'];
                } else {
                    Log::info("Item #{$index} validation passed");
                    $validatedItems[] = $result['validated_item'];
                }
            } catch (\Exception $e) {
                Log::error("Exception in validateSingleItem for item #{$index}", [
                    'error' => $e->getMessage(),
                    'line' => $e->getLine(),
                    'trace' => $e->getTraceAsString(),
                ]);

                $errors[] = [
                    'item' => $index,
                    'message' => 'Ошибка валидации товара: '.$e->getMessage(),
                    'code' => 'VALIDATION_ERROR',
                ];
            }
        }

        //        Log::info('=== END ORDER VALIDATION ===', [
        //            'valid' => empty($errors),
        //            'errors_count' => count($errors),
        //            'validated_items_count' => count($validatedItems),
        //        ]);

        return [
            'valid' => empty($errors),
            'errors' => $errors,
            'validated_items' => $validatedItems,
        ];
    }

    /**
     * Пересчитать цены позиций корзины для ОЦЕНКИ (без проверок остатков,
     * активности и совпадения цены с фронтом).
     *
     * Нужен публичным «прикидочным» расчётам — например, бесплатной доставке
     * (docs/tasks/free-shipping.md): там важна актуальная сумма выкупа после
     * товарных скидок и промокода, а не право оформить заказ. Цены с фронта
     * игнорируются полностью — источником правды остаётся бэкенд.
     *
     * @param  array  $items  [['product_id'=>int,'product_variant_id'=>?int,'quantity'=>int], ...]
     * @param  bool  $withTiers  учитывать ступенчатые акции; выключайте, если передана не вся корзина
     * @return array<int, array{product_id:int, quantity:int, price:float, is_gift:bool}>
     */
    public function priceItemsForEstimate(
        array $items,
        ?PromoCode $promoCode = null,
        ?Client $client = null,
        bool $withTiers = true
    ): array {
        $priced = [];
        $tierLines = $withTiers
            ? $this->tieredDiscountService->evaluate($items, $client?->id, $promoCode !== null)['lines']
            : [];
        $fixedPromoDiscounts = $promoCode ? $this->fixedPromoUnitDiscounts($items, $promoCode, $client, $tierLines) : [];

        foreach ($items as $index => $item) {
            $productId = (int) ($item['product_id'] ?? 0);
            $variantId = $item['product_variant_id'] ?? $item['variant_id'] ?? null;
            $quantity = max(0, (int) ($item['quantity'] ?? 0));

            if ($productId <= 0 || $quantity === 0) {
                continue;
            }

            $modelResult = $this->loadProductModel($productId, $variantId ? (int) $variantId : null);

            if (! $modelResult['success']) {
                continue;
            }

            try {
                $priceData = $this->calculateItemPrice(
                    $modelResult['model'],
                    $productId,
                    $variantId ? (int) $variantId : null,
                    $promoCode,
                    $client,
                    $tierLines[$index]['percent'] ?? 0.0
                );
            } catch (\Exception $e) {
                Log::warning('priceItemsForEstimate: failed to calculate price', [
                    'product_id' => $productId,
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            if (isset($fixedPromoDiscounts[$index]) && $priceData['promo_applied']) {
                $priceData['final_price'] = (float) $priceData['final_price'] + (float) $priceData['promo_discount'] - $fixedPromoDiscounts[$index];
            }

            $priced[] = [
                'product_id' => $productId,
                'quantity' => $quantity,
                'price' => round((float) $priceData['final_price'], 2),
                'is_gift' => false,
            ];
        }

        return $priced;
    }

    /**
     * Фиксированный промокод даёт скидку на весь заказ: номинал распределяется по
     * позициям корзины пропорционально их стоимости (PromoCode::allocateFixedDiscount).
     *
     * @return array<int, float> индекс позиции => скидка на одну штуку (пусто для %-промокодов)
     */
    private function fixedPromoUnitDiscounts(array $items, PromoCode $promoCode, ?Client $client, array $tierLines = []): array
    {
        if ($promoCode->discount_type !== 'fixed') {
            return [];
        }

        $lines = [];
        foreach ($items as $index => $item) {
            $productId = (int) ($item['product_id'] ?? 0);
            $variantId = $item['product_variant_id'] ?? $item['variant_id'] ?? null;
            $quantity = (int) ($item['quantity'] ?? 0);

            if ($productId <= 0 || $quantity <= 0) {
                continue;
            }

            $modelResult = $this->loadProductModel($productId, $variantId ? (int) $variantId : null);
            if (! $modelResult['success']) {
                continue;
            }

            try {
                $priceData = $this->calculateItemPrice(
                    $modelResult['model'],
                    $productId,
                    $variantId ? (int) $variantId : null,
                    $promoCode,
                    $client,
                    $tierLines[$index]['percent'] ?? 0.0
                );
            } catch (\Throwable $e) {
                continue;
            }

            if (! $priceData['promo_applied']) {
                continue;
            }

            $lines[$index] = [
                'base_unit' => (float) $priceData['final_price'] + (float) $priceData['promo_discount'],
                'quantity' => $quantity,
            ];
        }

        return $promoCode->allocateFixedDiscount($lines);
    }

    private function validateSingleItem(
        array $item,
        int $index,
        ?PromoCode $promoCode = null,
        ?Client $client = null,
        ?float $fixedPromoUnitDiscount = null,
        ?array $tierLine = null
    ): array
    {
        $productId = $item['product_id'];
        $variantId = $item['product_variant_id'] ?? null;
        $frontendPrice = (float) $item['price'];
        $quantity = (int) $item['quantity'];
        $colorId = $item['color_id'] ?? null;

        //        Log::info("Step 1: Loading product model", [
        //            'product_id' => $productId,
        //            'variant_id' => $variantId,
        //        ]);

        // 1. Загрузка модели товара или варианта
        $modelResult = $this->loadProductModel($productId, $variantId);
        if (! $modelResult['success']) {
            Log::warning('Product model not loaded', $modelResult);

            return [
                'error' => [
                    'item' => $index,
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'message' => $modelResult['message'],
                    'code' => 'PRODUCT_NOT_FOUND',
                ],
                'validated_item' => null,
            ];
        }

        $model = $modelResult['model'];
        //        Log::info("Product model loaded", [
        //            'model_type' => get_class($model),
        //            'model_id' => $model->id,
        //            'name' => $model->name,
        //        ]);

        // 2. Проверка активности
        //        Log::info("Step 2: Checking active status");
        $activeCheck = $this->checkProductActive($model, $index);
        if ($activeCheck) {
            return ['error' => $activeCheck, 'validated_item' => null];
        }

        // 2.5. У товара с вариантами (размерами) нужно выбрать вариант: без него остаток проверялся бы по сумме
        // всех размеров, а заказ ушёл бы на склад без размера (заказ 42099, 2026-11-27).
        $variantCheck = $this->checkVariantSelected($model, $variantId, $index);
        if ($variantCheck) {
            return ['error' => $variantCheck, 'validated_item' => null];
        }

        // 3. Проверка остатков
        //        Log::info("Step 3: Checking stock_quantity");
        $stockCheck = $this->checkProductStock($model, $quantity, $index);
        if ($stockCheck) {
            return ['error' => $stockCheck, 'validated_item' => null];
        }

        // 4. Проверка минимального количества
        //        Log::info("Step 4: Checking min quantity");
        $minQtyCheck = $this->checkMinimumQuantity($model, $quantity, $index);
        if ($minQtyCheck) {
            return ['error' => $minQtyCheck, 'validated_item' => null];
        }

        // 5. Проверка максимального количества
        //        Log::info("Step 5: Checking max quantity");
        $maxQtyCheck = $this->checkMaximumQuantity($model, $quantity, $index);
        if ($maxQtyCheck) {
            return ['error' => $maxQtyCheck, 'validated_item' => null];
        }

        // 6. Расчет цен с учетом скидок и промокода
        //        Log::info("Step 6: Calculating prices");
        try {
            $priceData = $this->calculateItemPrice($model, $productId, $variantId, $promoCode, $client, $tierLine['percent'] ?? 0.0);
            Log::info('Price calculated', $priceData);
        } catch (\Exception $e) {
            Log::error('Error calculating price', [
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);
            throw $e;
        }

        // Доля позиции в фиксированном промокоде на весь заказ (см. fixedPromoUnitDiscounts).
        if ($fixedPromoUnitDiscount !== null && $priceData['promo_applied']) {
            $promoBase = (float) $priceData['final_price'] + (float) $priceData['promo_discount'];
            $priceData['promo_discount'] = round($fixedPromoUnitDiscount, 2);
            $priceData['final_price'] = round($promoBase - $fixedPromoUnitDiscount, 2);
        }

        // 7. Проверка соответствия цены
        //        Log::info("Step 7: Checking price match");
        $priceCheck = $this->checkPriceMatch(
            $frontendPrice,
            $priceData['final_price'],
            $model,
            $index,
            $productId,
            $variantId,
            $priceData
        );

        if ($priceCheck) {
            return ['error' => $priceCheck, 'validated_item' => null];
        }

        // 8. Формируем валидированную позицию
        //        Log::info("Step 8: Item validated successfully");
        return [
            'error' => null,
            'validated_item' => [
                'product_id' => $productId,
                'variant_id' => $variantId,
                'color_id' => $colorId,
                'quantity' => $quantity,
                'original_price' => $priceData['original_price'],
                'price_after_discount' => $priceData['price_after_discount'],
                'final_price' => $priceData['final_price'],
                'discount_amount' => $priceData['discount_amount'],
                'promo_discount' => $priceData['promo_discount'],
                // Ступенчатая акция: уже входит в discount_amount, здесь — снимок для заказа.
                'tier_promotion_id' => $priceData['tier_discount'] > 0 ? $tierLine['promotion_id'] : null,
                'tier_discount_percent' => $priceData['tier_discount'] > 0 ? $tierLine['percent'] : null,
                'tier_discount' => $priceData['tier_discount'],
                'model' => $model,
                'name' => $model->name,
            ],
        ];
    }

    private function loadProductModel(int $productId, ?int $variantId): array
    {
        try {
            if ($variantId) {
                //                Log::info("Loading ProductVariant with relations");

                // Явно указываем, какие связи загружать
                $model = ProductVariant::with([
                    'product',
                    'unit',
                    'colors',
                ])->find($variantId);

                if (! $model) {
                    return [
                        'success' => false,
                        'message' => "Вариант товара #{$variantId} не найден",
                    ];
                }

                if ($model->product_id != $productId) {
                    return [
                        'success' => false,
                        'message' => "Вариант #{$variantId} не принадлежит продукту #{$productId}",
                    ];
                }

                // Проверяем, что discount() метод существует
                if (! method_exists($model, 'discount')) {
                    Log::warning("ProductVariant model doesn't have discount() method");
                }

                return ['success' => true, 'model' => $model];
            }

            Log::info('Loading Product with relations');

            $model = Product::with([
                'defaultUnit',
                'colors',
            ])->find($productId);

            if (! $model) {
                return [
                    'success' => false,
                    'message' => "Товар #{$productId} не найден",
                ];
            }

            // Проверяем, что discount() метод существует
            if (! method_exists($model, 'discount')) {
                Log::warning("Product model doesn't have discount() method");
            }

            return ['success' => true, 'model' => $model];

        } catch (\Exception $e) {
            Log::error('Error loading product model', [
                'product_id' => $productId,
                'variant_id' => $variantId,
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
            ]);

            return [
                'success' => false,
                'message' => 'Ошибка загрузки товара: '.$e->getMessage(),
            ];
        }
    }

    private function checkProductActive($model, int $index): ?array
    {
        // Для варианта мало флага самого варианта: если товар выключен или удалён, заказать его
        // нельзя (удалённый товар связь product не вернёт). Раньше проверялся только вариант,
        // и выключенный товар проходил оформление из старой корзины.
        $product = $model instanceof ProductVariant ? $model->product : $model;

        if (! $product || ! $product->is_active || ! $model->is_active) {
            return [
                'item' => $index,
                'message' => "Товар '".($product->name ?? $model->name)."' недоступен для заказа",
                'code' => 'PRODUCT_INACTIVE',
            ];
        }

        return null;
    }

    /**
     * Позиция без варианта допустима только у товара без вариантов. Если у товара есть активные варианты
     * (размеры), а пришёл он без варианта, оформить его нельзя: это путь «в корзину» из избранного без выбора
     * размера и старые корзины в браузерах.
     */
    private function checkVariantSelected($model, ?int $variantId, int $index): ?array
    {
        if ($variantId || $model instanceof ProductVariant || ! $model instanceof Product) {
            return null;
        }

        if (! $model->activeVariants()->exists()) {
            return null;
        }

        return [
            'item' => $index,
            'product_id' => $model->id,
            'message' => "Выберите размер для товара «{$model->name}»: уберите его из корзины и добавьте со страницы товара, выбрав размер.",
            'code' => 'VARIANT_REQUIRED',
        ];
    }

    private function checkProductStock($model, int $quantity, int $index): ?array
    {

        $stockQuantity = $model->stock_quantity ?? 0;

        if ($stockQuantity < $quantity) {
            return [
                'item' => $index,
                'message' => "Недостаточно товара '{$model->name}' на складе",
                'available' => $stockQuantity,
                'requested' => $quantity,
                'code' => 'INSUFFICIENT_STOCK',
            ];
        }

        return null;
    }

    private function checkMinimumQuantity($model, int $quantity, int $index): ?array
    {
        if ($model->min_order_quantity && $quantity < $model->min_order_quantity) {
            return [
                'item' => $index,
                'message' => "Минимальное количество для заказа товара '{$model->name}': {$model->min_order_quantity}",
                'min_quantity' => $model->min_order_quantity,
                'code' => 'MIN_QUANTITY_NOT_MET',
            ];
        }

        return null;
    }

    private function checkMaximumQuantity($model, int $quantity, int $index): ?array
    {
        if ($model->max_order_quantity && $quantity > $model->max_order_quantity) {
            return [
                'item' => $index,
                'message' => "Максимальное количество для заказа товара '{$model->name}': {$model->max_order_quantity}",
                'max_quantity' => $model->max_order_quantity,
                'code' => 'MAX_QUANTITY_EXCEEDED',
            ];
        }

        return null;
    }

    private function calculateItemPrice(
        $model,
        int $productId,
        ?int $variantId,
        ?PromoCode $promoCode,
        ?Client $client = null,
        float $tierPercent = 0.0
    ): array
    {
        Log::info('Calculating price', [
            'original_price' => $model->price,
            'has_promo' => $promoCode !== null,
        ]);

        $originalPrice = $model->price;
        $originalOldPrice = $model->old_price;

        // Применяем скидку товара
        Log::info('Applying product discount');
        try {
            $customerType = $client ? Discount::CUSTOMER_TYPE_AUTHORIZED : Discount::CUSTOMER_TYPE_GUEST;
            $this->applyDiscountToProduct($model, $customerType);
        } catch (\Exception $e) {
            Log::error('Error applying discount to product', [
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }

        // Ступенчатая акция — от цены после скидки товара; промокод ниже считается уже от этой цены.
        $tierDiscount = TieredDiscountService::unitDiscount((float) $model->price, $tierPercent);
        if ($tierDiscount > 0) {
            $model->price = round((float) $model->price - $tierDiscount, 2);
        }

        $priceAfterDiscount = $model->price;
        $discountAmount = $originalPrice - $priceAfterDiscount;

        $finalPrice = $priceAfterDiscount;
        $promoDiscount = 0;
        $promoApplied = false;

        // Применяем промокод если есть
        if ($promoCode) {
            Log::info('Applying promo code');
            try {
                $promoResult = $this->applyPromoCodeToItem($model, $promoCode, $productId, $variantId);

                if ($promoResult['applied']) {
                    $finalPrice = $promoResult['final_price'];
                    $promoDiscount = $promoResult['promo_discount'];
                    $promoApplied = true;
                }
            } catch (\Exception $e) {
                Log::error('Error applying promo code', [
                    'error' => $e->getMessage(),
                    'line' => $e->getLine(),
                ]);
                throw $e;
            }
        }

        return [
            'original_price' => round($originalPrice, 2),
            'price_after_discount' => round($priceAfterDiscount, 2),
            'final_price' => round($finalPrice, 2),
            'discount_amount' => round($discountAmount, 2),
            'promo_discount' => round($promoDiscount, 2),
            'promo_applied' => $promoApplied,
            'has_discount' => $model->discount_id !== null || $tierDiscount > 0,
            'tier_discount' => $tierDiscount,
        ];
    }

    private function applyPromoCodeToItem($model, PromoCode $promoCode, int $productId, ?int $variantId): array
    {
        if (! $this->isPromoApplicableToProduct($promoCode, $productId, $variantId)) {
            return [
                'applied' => false,
                'final_price' => $model->price,
                'promo_discount' => 0,
            ];
        }

        $this->applyPromoCodeToProduct($model, $promoCode);

        if ($model->promo_code_applicable ?? false) {
            return [
                'applied' => true,
                'final_price' => $model->price_with_promo ?? $model->price,
                'promo_discount' => $model->promo_code_discount ?? 0,
            ];
        }

        return [
            'applied' => false,
            'final_price' => $model->price,
            'promo_discount' => 0,
        ];
    }

    private function isPromoApplicableToProduct(PromoCode $promoCode, int $productId, ?int $variantId): bool
    {
        if ($promoCode->excludesProduct($productId)) {
            return false;
        }

        if ($promoCode->type === 'all' || $promoCode->applies_to_all_products) {
            return true;
        }

        if ($promoCode->type === 'specific') {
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

    private function checkPriceMatch(
        float $frontendPrice,
        float $calculatedPrice,
        $model,
        int $index,
        int $productId,
        ?int $variantId,
        array $priceData
    ): ?array {
        $priceDifference = abs($calculatedPrice - $frontendPrice);

        // Если применён промокод, фронт мог прислать цену ДО применения промокода
        // (например, админ-форма создания заказа не пересчитывает позиции при выборе купона —
        // промо-скидка применяется на уровне заказа в applyPromoCodeToOrder).
        // Допускаем такую цену тоже — final_price всё равно определяется бэком.
        if ($priceDifference > 0.01 && $priceData['promo_applied']) {
            $priceDifference = abs($priceData['price_after_discount'] - $frontendPrice);
        }

        // Если расчётная цена бэка МЕНЬШЕ цены с фронта — пропускаем заказ.
        // Клиент в выигрыше: он рассчитывал заплатить больше, мы посчитаем по новой
        // (более низкой) цене. Заказ создаётся с final_price из priceData, который
        // возвращается из этой же функции выше — клиент платит ровно сколько
        // должен по актуальным скидкам.
        // Такое расхождение случается, когда у юзера в localStorage висит «старая»
        // цена товара, а на бэке уже активирована/обновлена скидка.
        // PRICE_MISMATCH оставляем только если расчётная цена ВЫШЕ — там нужно
        // явное подтверждение клиента, что он готов заплатить больше.
        if ($priceDifference > 0.01 && $calculatedPrice < $frontendPrice) {
            Log::info('Backend price is lower than frontend price — order accepted with backend price', [
                'product_id' => $productId,
                'variant_id' => $variantId,
                'frontend_price' => $frontendPrice,
                'actual_price' => $calculatedPrice,
                'price_difference' => $priceDifference,
            ]);

            return null;
        }

        if ($priceDifference > 0.01) {
            return [
                'item' => $index,
                'product_id' => $productId,
                'variant_id' => $variantId,
                'name' => $model->name,
                'message' => "Цена товара '{$model->name}' изменилась. Пожалуйста, обновите корзину.",
                'frontend_price' => round($frontendPrice, 2),
                'actual_price' => round($calculatedPrice, 2),
                'original_price' => round($priceData['original_price'], 2),
                'discount_applied' => $priceData['has_discount'],
                'promo_applied' => $priceData['promo_applied'],
                'price_difference' => round($priceDifference, 2),
                'code' => 'PRICE_MISMATCH',
            ];
        }

        return null;
    }

    /**
     * Пересчитать промо-скидку для позиций существующего заказа.
     *
     * Отличие от validateOrderItems:
     *  item.price уже содержит финальную цену после авто-скидки — не применяем её повторно.
     *
     * @param  array     $items       Позиции из БД (order_items)
     * @param  PromoCode $promoCode   Применяемый промокод
     */
    public function recalculatePromoForExistingItems(
        array $items,
        PromoCode $promoCode
    ): array {
        $validatedItems = [];

        foreach ($items as $item) {
            $productId = $item['product_id'];
            $variantId = $item['variant_id'] ?? $item['product_variant_id'] ?? null;
            $currentPrice = (float) $item['price'];                       // после авто-скидки
            $autoDiscount = (float) ($item['current_discount'] ?? 0);     // авто-скидка за штуку
            $originalPrice = round($currentPrice + $autoDiscount, 2);      // оригинал до авто
            $hasDiscount = $autoDiscount > 0.001;
            $quantity = (int) $item['quantity'];

            if (! $this->isPromoApplicableToProduct($promoCode, $productId, $variantId)) {
                // Промо не применяется — позиция остаётся с авто-скидкой как была.
                $validatedItems[] = [
                    'product_id'           => $productId,
                    'variant_id'           => $variantId,
                    'color_id'             => $item['color_id'] ?? null,
                    'quantity'             => $quantity,
                    'original_price'       => $originalPrice,
                    'price_after_discount' => $currentPrice,
                    'final_price'          => $currentPrice,
                    'discount_amount'      => round($autoDiscount, 2),
                    'promo_discount'       => 0,
                    'total_discount'       => round($autoDiscount, 2),
                    'promo_applied'        => false,
                ];
                continue;
            }

            // Учитываем discount_behavior: replace/stack/skip считаются от
            // правильной базы (оригинал vs текущая цена).
            $result = $promoCode->calculateFinalPrice($originalPrice, $currentPrice, $hasDiscount);
            $finalPrice = round((float) $result['final_price'], 2);
            $promoDiscount = round((float) $result['promo_discount'], 2);
            // total_discount = оригинал − финальная цена. Для replace это «съест»
            // авто-скидку (промо применяется к оригиналу), для stack — оставит её
            // нетронутой (промо поверх), для skip — равно auto без промо.
            $totalDiscount = round($originalPrice - $finalPrice, 2);

            $validatedItems[] = [
                'product_id'           => $productId,
                'variant_id'           => $variantId,
                'color_id'             => $item['color_id'] ?? null,
                'quantity'             => $quantity,
                'original_price'       => $originalPrice,
                'price_after_discount' => $currentPrice,
                'final_price'          => $finalPrice,
                // discount_amount = «не-промо» часть итоговой скидки
                // (то, что осталось от авто после применения промо по
                // выбранному discount_behavior).
                'discount_amount'      => max(0.0, round($totalDiscount - $promoDiscount, 2)),
                'promo_discount'       => $promoDiscount,
                'total_discount'       => $totalDiscount,
                'promo_applied'        => $promoDiscount > 0,
            ];
        }

        // Фиксированный промокод — скидка на весь заказ: перераспределяем номинал
        // по позициям, к которым он применился.
        if ($promoCode->discount_type === 'fixed') {
            $lines = [];
            foreach ($validatedItems as $i => $row) {
                if (! empty($row['promo_applied'])) {
                    $lines[$i] = [
                        'base_unit' => (float) $row['final_price'] + (float) $row['promo_discount'],
                        'quantity'  => (int) $row['quantity'],
                    ];
                }
            }

            foreach ($promoCode->allocateFixedDiscount($lines) as $i => $unitDiscount) {
                $row = $validatedItems[$i];
                $base = (float) $row['final_price'] + (float) $row['promo_discount'];
                $final = round($base - $unitDiscount, 2);
                $total = round((float) $row['original_price'] - $final, 2);
                $validatedItems[$i]['final_price'] = $final;
                $validatedItems[$i]['promo_discount'] = round($unitDiscount, 2);
                $validatedItems[$i]['total_discount'] = $total;
                $validatedItems[$i]['discount_amount'] = max(0.0, round($total - $unitDiscount, 2));
                $validatedItems[$i]['promo_applied'] = $unitDiscount > 0;
            }
        }

        return $validatedItems;
    }

    public function calculateOrderTotals(array $validatedItems): array
    {
        $orderTotal = 0;
        $totalDiscount = 0;
        $totalPromoDiscount = 0;
        $itemsCount = 0;

        foreach ($validatedItems as $item) {
            $quantity = $item['quantity'];
            $subtotal = $item['final_price'] * $quantity;
            $discountAmount = $item['discount_amount'] * $quantity;
            $promoDiscount = $item['promo_discount'] * $quantity;

            $orderTotal += $subtotal;
            $totalDiscount += $discountAmount;
            $totalPromoDiscount += $promoDiscount;
            $itemsCount += $quantity;
        }

        return [
            'order_total' => round($orderTotal, 2),
            'total_discount' => round($totalDiscount, 2),
            'total_promo_discount' => round($totalPromoDiscount, 2),
            'total_savings' => round($totalDiscount + $totalPromoDiscount, 2),
            'items_count' => $itemsCount,
        ];
    }
}
