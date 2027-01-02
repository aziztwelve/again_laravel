<?php

namespace App\Services\Order;

use App\Models\Order;
use App\Models\PromoCodeUsage;
use App\Models\PromotionUsage;
use Illuminate\Support\Facades\DB;

/**
 * Использование промокода и акций заказом: отмена его возвращает, возврат заказа в работу — занимает снова.
 * Копия заказа занимает промокод сама: скидка в ней остаётся, даже если исходный заказ отменят.
 * Сам заказ (промокод, цены, подарки) не меняется. Счётчики меняются ровно на число записей об использовании,
 * поэтому повторный вызов ничего не портит.
 */
class OrderUsageService
{
    public function release(Order $order): void
    {
        $this->releasePromoCode($order);

        $counts = PromotionUsage::where('order_id', $order->id)
            ->selectRaw('promotion_id, COUNT(*) as uses')
            ->groupBy('promotion_id')
            ->pluck('uses', 'promotion_id');
        foreach ($counts as $promotionId => $uses) {
            PromotionUsage::where('order_id', $order->id)->where('promotion_id', $promotionId)->delete();
            $this->decrement('promotions', (int) $promotionId, (int) $uses);
        }
    }

    public function releasePromoCode(Order $order): void
    {
        if (! $order->promo_code_id) {
            return;
        }

        $uses = PromoCodeUsage::where('order_id', $order->id)
            ->where('promo_code_id', $order->promo_code_id)
            ->delete();
        $this->decrement('promo_codes', (int) $order->promo_code_id, $uses);
    }

    /** Заказ вернули из отмены: скидки в нём остались, значит использование снова занято. */
    public function retake(Order $order): void
    {
        $this->retakePromoCode($order);
        $this->retakePromotions($order);
    }

    public function retakePromoCode(Order $order): void
    {
        $usages = fn () => PromoCodeUsage::where('order_id', $order->id)->where('promo_code_id', $order->promo_code_id);
        if (! $order->promo_code_id || $usages()->exists()) {
            return;
        }

        $released = $usages()->onlyTrashed()->latest('id')->first();
        if ($released) {
            $released->restore();
        } else {
            PromoCodeUsage::create([
                'promo_code_id' => $order->promo_code_id,
                'client_id' => $order->client_id,
                'order_id' => $order->id,
                'discount_amount' => round((float) $order->total_promo_discount, 2),
            ]);
        }
        DB::table('promo_codes')->where('id', $order->promo_code_id)->increment('times_used');
    }

    private function retakePromotions(Order $order): void
    {
        if (PromotionUsage::where('order_id', $order->id)->exists()) {
            return;
        }

        $items = $order->items()->get();
        $rows = [];
        foreach ($items->where('is_gift', true)->whereNotNull('promotion_id') as $gift) {
            $rows[] = [
                'promotion_id' => $gift->promotion_id,
                'gift_product_id' => $gift->product_id,
                'gift_product_variant_id' => $gift->product_variant_id,
                'gift_quantity' => $gift->quantity,
                'used_discount_instead' => false,
            ];
        }

        // Скидка вместо подарка и скидка по ступеням: подарочной позиции нет, акция видна по заказу и позициям.
        $withoutGift = $items->pluck('tier_promotion_id')->push($order->promotion_id)->filter()->unique()
            ->diff(array_column($rows, 'promotion_id'));
        foreach ($withoutGift as $promotionId) {
            $rows[] = [
                'promotion_id' => $promotionId,
                'gift_product_id' => null,
                'gift_quantity' => 0,
                'used_discount_instead' => true,
            ];
        }

        foreach ($rows as $row) {
            PromotionUsage::create($row + ['order_id' => $order->id, 'client_id' => $order->client_id]);
            DB::table('promotions')->where('id', $row['promotion_id'])->increment('times_used');
        }
    }

    private function decrement(string $table, int $id, int $uses): void
    {
        if ($uses > 0) {
            DB::table($table)->where('id', $id)
                ->update(['times_used' => DB::raw('GREATEST(CAST(times_used AS SIGNED) - '.$uses.', 0)')]);
        }
    }
}
