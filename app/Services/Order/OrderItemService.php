<?php

namespace App\Services\Order;

use App\Models\Order;
use Illuminate\Support\Facades\Log;

/**
 * Явные действия «добавить позицию» и «удалить позицию» (POST/DELETE /orders/{id}/items).
 *
 * Админка сохраняет позиции через PUT /orders/{id}; эти методы нужны другим клиентам API и идут
 * тем же путём: меняют список позиций и отдают его в OrderUpdateService, поэтому автоскидки, промокод,
 * бесплатная доставка, итог, история и выгрузка в МойСклад работают одинаково (пробел G9).
 */
class OrderItemService
{
    public function __construct(
        protected OrderValidationService $validationService,
        protected OrderUpdateService $updateService,
    ) {}

    /**
     * Добавить позиции в заказ
     *
     * @return array|null ['success' => bool, 'errors' => array|null]
     */
    public function addItems(Order $order, array $items): ?array
    {
        try {
            // Проверяем позиции (наличие, активность товара); цены считает общий путь правки заказа.
            $itemsValidation = $this->validationService->validateOrderItems(
                $items,
                $order->promoCode,
                null,
                $order->client
            );

            if (! $itemsValidation['valid']) {
                return [
                    'success' => false,
                    'errors' => $itemsValidation['errors'],
                ];
            }

            $merged = array_merge($this->currentItems($order), array_map(fn (array $item) => [
                'product_id' => $item['product_id'],
                'product_variant_id' => $item['product_variant_id'] ?? null,
                'color_id' => $item['color_id'] ?? null,
                'quantity' => $item['quantity'],
                'price' => $item['price'],
            ], $items));

            // Те же правила подарков, что у PUT (платная позиция и подарок одного товара не уживаются).
            if ($problem = $this->updateService->shopGiftProblem($order, $merged)) {
                return ['success' => false, 'errors' => [['message' => $problem, 'code' => 'GIFT_CONFLICT']]];
            }

            if (! $this->updateService->update($order, ['items' => $merged])) {
                return null;
            }

            Log::info('Items added to order', [
                'order_id' => $order->id,
                'items_count' => count($items),
            ]);

            return ['success' => true, 'errors' => null];

        } catch (\Exception $e) {
            Log::error('Failed to add items to order', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Удалить позицию из заказа
     */
    public function removeItem(Order $order, int $itemId): bool
    {
        try {
            $current = $this->currentItems($order);

            if (! collect($current)->contains('id', $itemId)) {
                return false;
            }

            // Последнюю позицию не удаляем: пустой список общий путь правки игнорирует.
            if (count($current) === 1) {
                Log::warning('Cannot remove last item from order', [
                    'order_id' => $order->id,
                    'item_id' => $itemId,
                ]);

                return false;
            }

            $remaining = array_values(array_filter($current, fn (array $item) => $item['id'] !== $itemId));

            if (! $this->updateService->update($order, ['items' => $remaining])) {
                return false;
            }

            Log::info('Item removed from order', [
                'order_id' => $order->id,
                'item_id' => $itemId,
            ]);

            return true;

        } catch (\Exception $e) {
            Log::error('Failed to remove item from order', [
                'order_id' => $order->id,
                'item_id' => $itemId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Проверить можно ли изменять позиции заказа: единое правило с PUT — «Новый», «Согласован», «В работе».
     */
    public function canModifyItems(Order $order): bool
    {
        return ! $this->updateService->isCompositionLocked($order);
    }

    /** Позиции заказа в формате, который принимает OrderUpdateService (с id и признаком подарка). */
    private function currentItems(Order $order): array
    {
        return $order->items()->get()->map(fn ($item) => [
            'id' => $item->id,
            'product_id' => $item->product_id,
            'product_variant_id' => $item->product_variant_id,
            'color_id' => $item->color_id,
            'legacy_sku' => $item->legacy_sku,
            'legacy_name' => $item->legacy_name,
            'quantity' => $item->quantity,
            'price' => (float) $item->price,
            'is_gift' => (bool) $item->is_gift,
        ])->all();
    }
}
