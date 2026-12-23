<?php

namespace App\Services\Promotion;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PromoCode;
use App\Models\Promotion;
use App\Models\PromotionTier;
use App\Services\Order\OrderHistoryService;

/**
 * Ступенчатая скидка акции: чем больше участвующих товаров в корзине, тем выше процент.
 *
 * Правила (docs/tasks/promotions-tiered-discount.md):
 *  - считаются штуки всех участвующих товаров вместе, а не каждой позиции отдельно;
 *  - снятые с продажи товары не считаются;
 *  - действует одна, самая высокая достигнутая ступень — на все участвующие товары;
 *  - процент берётся от цены после скидки товара, промокод считается уже от новой цены;
 *  - если товар попал в несколько ступенчатых акций, берётся наибольший процент (не сумма);
 *  - если акция не разрешает промокоды, а промокод введён, ступенчатая скидка не действует.
 *
 * Скидку всегда считает сервер: с витрины и из админки процент не принимается.
 */
class TieredDiscountService
{
    public function __construct(
        protected OrderHistoryService $historyService,
    ) {}

    /** Скидка на одну штуку от цены $price. */
    public static function unitDiscount(float $price, float $percent): float
    {
        return $percent > 0 && $price > 0 ? round($price * min($percent, 100) / 100, 2) : 0.0;
    }

    /**
     * @param  array  $items  позиции корзины: product_id, product_variant_id|variant_id, quantity, is_gift
     * @return array{
     *     lines: array<int|string, array{promotion_id: int, percent: float}>,
     *     promotions: array<int, array<string, mixed>>
     * } lines — скидка по ключам позиций; promotions — состояние акций для показа покупателю
     */
    public function evaluate(array $items, ?int $clientId = null, bool $hasPromoCode = false): array
    {
        $empty = ['lines' => [], 'promotions' => []];
        $productIds = array_values(array_unique(array_filter(
            array_map(fn ($item) => (int) ($item['product_id'] ?? 0), $items)
        )));
        if ($productIds === []) {
            return $empty;
        }

        $promotions = Promotion::availableForClient($clientId)
            ->currentlyRunning()
            ->where('type', Promotion::TYPE_TIERED_DISCOUNT)
            ->whereHas('triggerProducts', fn ($query) => $query->whereIn('products.id', $productIds))
            ->with([
                'tiers',
                'triggerProducts' => fn ($query) => $query->whereIn('products.id', $productIds),
            ])
            ->orderByDesc('priority')
            ->orderBy('id')
            ->get();
        if ($promotions->isEmpty()) {
            return $empty;
        }

        $giftCardIds = Product::whereIn('id', $productIds)
            ->where('name', PromoCode::GIFT_CARD_PRODUCT_NAME)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $items = $this->availableItems($items, $productIds);
        $lines = [];
        $states = [];
        foreach ($promotions as $promotion) {
            $participating = $this->participatingLines($promotion, $items, $giftCardIds);
            if ($participating === [] || $promotion->tiers->isEmpty()) {
                continue;
            }

            $quantity = array_sum($participating);
            /** @var PromotionTier|null $current */
            $current = $promotion->tiers->last(fn (PromotionTier $tier) => $tier->min_quantity <= $quantity);
            /** @var PromotionTier|null $next */
            $next = $promotion->tiers->first(fn (PromotionTier $tier) => $tier->min_quantity > $quantity);
            $blocked = $hasPromoCode && ! $promotion->allowsPromoCodes();

            $states[] = [
                'id' => $promotion->id,
                'name' => $promotion->name,
                'description' => $promotion->description,
                'allow_promo_codes' => $promotion->allowsPromoCodes(),
                'blocked_by_promo_code' => $blocked,
                'quantity' => $quantity,
                'tiers' => $promotion->tiers->map(fn (PromotionTier $tier) => $this->tierState($tier))->values()->all(),
                'current' => $current ? $this->tierState($current) : null,
                'next' => $next ? $this->tierState($next) + ['missing' => $next->min_quantity - $quantity] : null,
            ];

            if (! $current || $blocked) {
                continue;
            }
            foreach (array_keys($participating) as $key) {
                if (($lines[$key]['percent'] ?? 0.0) < $current->discount_percent) {
                    $lines[$key] = ['promotion_id' => (int) $promotion->id, 'percent' => (float) $current->discount_percent];
                }
            }
        }

        return ['lines' => $lines, 'promotions' => $states];
    }

    /**
     * Записать применённые акции в заказ: использование, счётчик и строка в истории заказа.
     *
     * @param  array<int, array<string, mixed>>  $validatedItems  OrderValidationService::validateOrderItems()['validated_items']
     */
    public function recordForOrder(Order $order, array $validatedItems): void
    {
        $groups = collect($validatedItems)
            ->filter(fn ($item) => ! empty($item['tier_promotion_id']))
            ->groupBy('tier_promotion_id');

        foreach ($groups as $promotionId => $items) {
            $promotion = Promotion::find($promotionId);
            if (! $promotion) {
                continue;
            }

            $quantity = (int) $items->sum('quantity');
            $promotion->usages()->create([
                'order_id' => $order->id,
                'client_id' => $order->client_id,
                'gift_product_id' => null,
                'gift_quantity' => 0,
                'used_discount_instead' => true,
            ]);
            $promotion->increment('times_used');

            $amount = $items->sum(fn ($item) => (float) $item['tier_discount'] * (int) $item['quantity']);
            $this->historyService->logNote($order, sprintf(
                'Скидка по акции «%s»: %s%% на %d шт., −%s ₽',
                $promotion->name,
                $this->percentLabel((float) $items->first()['tier_discount_percent']),
                $quantity,
                number_format($amount, 2, ',', ' ')
            ));
        }
    }

    /**
     * Скидка по снимку в позиции заказа: процент зафиксирован при оформлении и не зависит от того,
     * действует ли акция сейчас. Промокод, который акция не разрешает, отключает и эту скидку.
     */
    public function snapshotUnitDiscount(Order $order, $item, float $price): float
    {
        $percent = (float) ($item->tier_discount_percent ?? 0);
        if ($percent <= 0 || $item->is_gift) {
            return 0.0;
        }

        if ($order->promo_code_id && ! $this->promotionAllowsPromoCodes((int) $item->tier_promotion_id)) {
            return 0.0;
        }

        return self::unitDiscount($price, $percent);
    }

    /**
     * Снятые с продажи товары и варианты в ступень не идут: из корзины они уйдут, и скидка,
     * обещанная с их учётом, не совпала бы с расчётом заказа.
     */
    private function availableItems(array $items, array $productIds): array
    {
        $activeProducts = Product::whereIn('id', $productIds)->where('is_active', true)->pluck('id')->flip();
        $variantOf = fn (array $item) => (int) ($item['product_variant_id'] ?? $item['variant_id'] ?? 0);
        $activeVariants = ProductVariant::whereIn('id', array_filter(array_map($variantOf, $items)))
            ->where('is_active', true)
            ->pluck('id')
            ->flip();

        return array_filter($items, fn (array $item) => $activeProducts->has((int) ($item['product_id'] ?? 0))
            && (! $variantOf($item) || $activeVariants->has($variantOf($item))));
    }

    private function promotionAllowsPromoCodes(int $promotionId): bool
    {
        return (bool) Promotion::withTrashed()->find($promotionId)?->allowsPromoCodes();
    }

    /**
     * Участвующие позиции: ключ позиции => количество штук. Отмеченные в акции варианты учитываются,
     * подарки и подарочные сертификаты не считаются.
     *
     * @return array<int|string, int>
     */
    private function participatingLines(Promotion $promotion, array $items, array $giftCardIds): array
    {
        $products = $promotion->triggerProducts->keyBy('id');
        $result = [];
        foreach ($items as $key => $item) {
            $productId = (int) ($item['product_id'] ?? 0);
            $quantity = (int) ($item['quantity'] ?? 0);
            $product = $products->get($productId);
            if (! $product || $quantity <= 0 || ! empty($item['is_gift']) || in_array($productId, $giftCardIds, true)) {
                continue;
            }

            $allowed = array_map('intval', $product->pivot->variant_ids ?? []);
            $variantId = (int) ($item['product_variant_id'] ?? $item['variant_id'] ?? 0);
            if ($allowed && ! in_array($variantId, $allowed, true)) {
                continue;
            }

            $result[$key] = $quantity;
        }

        return $result;
    }

    /** @return array{min_quantity: int, discount_percent: float} */
    private function tierState(PromotionTier $tier): array
    {
        return ['min_quantity' => $tier->min_quantity, 'discount_percent' => $tier->discount_percent];
    }

    private function percentLabel(float $percent): string
    {
        return rtrim(rtrim(number_format($percent, 2, ',', ''), '0'), ',');
    }
}
