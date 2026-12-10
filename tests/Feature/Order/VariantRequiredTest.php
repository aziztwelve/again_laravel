<?php

namespace Tests\Feature\Order;

use App\Models\Color;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Order\OrderValidationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Заказ 42099 (2026-11-27): «Набор белья» с размерами оформили без варианта. Остаток сверялся по сумме всех
 * размеров, заказ ушёл на склад без размера. Путь на витрине: кнопка «в корзину» в «Избранном». Нужна БД.
 */
class VariantRequiredTest extends TestCase
{
    use DatabaseTransactions;

    private function product(array $attrs = []): Product
    {
        return Product::create(array_merge([
            'name' => 'Набор белья '.uniqid(),
            'is_active' => true,
            'stock_quantity' => 58,
            'price' => 8970,
        ], $attrs));
    }

    private function variant(Product $product, bool $active = true, string $name = 'L'): ProductVariant
    {
        return ProductVariant::create([
            'product_id' => $product->id,
            'color_id' => Color::create(['name' => 'Чёрный '.uniqid(), 'code' => '#000000'])->id,
            'name' => $name,
            'sku' => 'set-'.uniqid(),
            'price' => 8970,
            'stock_quantity' => 10,
            'is_active' => $active,
        ]);
    }

    /** @return array<int, string> коды ошибок проверки одной позиции */
    private function codes(Product $product, ?int $variantId): array
    {
        $result = app(OrderValidationService::class)->validateOrderItems([[
            'product_id' => $product->id, 'product_variant_id' => $variantId, 'quantity' => 1, 'price' => 8970,
        ]]);

        return array_column($result['errors'], 'code');
    }

    public function test_product_with_sizes_cannot_be_ordered_without_a_variant(): void
    {
        $product = $this->product();
        $this->variant($product);

        $result = app(OrderValidationService::class)->validateOrderItems([[
            'product_id' => $product->id, 'product_variant_id' => null, 'quantity' => 1, 'price' => 8970,
        ]]);

        $this->assertFalse($result['valid']);
        $this->assertSame('VARIANT_REQUIRED', $result['errors'][0]['code']);
        $this->assertStringContainsString('Выберите размер для товара «'.$product->name.'»', $result['errors'][0]['message']);
        $this->assertSame([], $result['validated_items']);
    }

    public function test_the_size_less_line_is_refused_even_when_the_product_total_stock_is_positive(): void
    {
        // Общий остаток товара положителен, но размер не выбран: проверять остаток нечем.
        $product = $this->product(['stock_quantity' => 999]);
        $this->variant($product);

        $this->assertSame(['VARIANT_REQUIRED'], $this->codes($product, null));
    }

    public function test_a_chosen_size_is_not_refused_for_the_missing_variant(): void
    {
        $product = $this->product();
        $variant = $this->variant($product);

        $this->assertNotContains('VARIANT_REQUIRED', $this->codes($product, $variant->id));
    }

    public function test_product_without_variants_is_still_orderable_without_one(): void
    {
        $product = $this->product(['name' => 'Подарочный сертификат '.uniqid(), 'price' => 5000]);

        $this->assertNotContains('VARIANT_REQUIRED', $this->codes($product, null));
    }

    public function test_inactive_and_deleted_variants_do_not_make_a_variant_mandatory(): void
    {
        $product = $this->product();
        $this->variant($product, active: false);
        $this->variant($product)->delete();

        $this->assertNotContains('VARIANT_REQUIRED', $this->codes($product, null));
    }
}
