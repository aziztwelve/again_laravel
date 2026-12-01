<?php

namespace Tests\Feature\Cart;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Order\OrderValidationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Выключенный или удалённый товар нельзя заказать, даже если его вариант остался включённым
 * (так тестовый товар «Тестовая оплата 5 ₽» попал в заказ 42178).
 */
class DisabledProductCheckoutTest extends TestCase
{
    use DatabaseTransactions;

    private function product(array $attrs = []): Product
    {
        return Product::create(array_merge([
            'name' => 'Disabled test '.uniqid(),
            'slug' => 'disabled-test-'.uniqid(),
            'price' => 100,
            'currency' => 'RUB',
            'is_active' => true,
            'has_variants' => true,
            'stock_quantity' => 10,
        ], $attrs));
    }

    private function variant(Product $product): ProductVariant
    {
        return ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'M',
            'sku' => 'dis-'.uniqid(),
            'price' => 100,
            'type' => 'simple',
            'is_active' => true,
            'stock_quantity' => 10,
        ]);
    }

    private function validate(Product $product, ProductVariant $variant): array
    {
        return app(OrderValidationService::class)->validateOrderItems([[
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'quantity' => 1,
            'price' => 100,
        ]]);
    }

    public function test_active_product_with_active_variant_passes_checkout(): void
    {
        $product = $this->product();
        $result = $this->validate($product, $this->variant($product));

        $this->assertTrue($result['valid'], json_encode($result['errors']));
    }

    public function test_checkout_rejects_variant_of_disabled_product(): void
    {
        $product = $this->product(['is_active' => false]);
        $result = $this->validate($product, $this->variant($product));

        $this->assertFalse($result['valid']);
        $this->assertSame('PRODUCT_INACTIVE', $result['errors'][0]['code']);
    }

    public function test_checkout_rejects_variant_of_deleted_product(): void
    {
        $product = $this->product();
        $variant = $this->variant($product);
        $product->delete();

        $result = $this->validate($product, $variant->fresh());

        $this->assertFalse($result['valid']);
        $this->assertSame('PRODUCT_INACTIVE', $result['errors'][0]['code']);
    }

    public function test_cart_refresh_marks_variant_of_disabled_product_unavailable(): void
    {
        $product = $this->product(['is_active' => false]);
        $variant = $this->variant($product);

        $this->postJson('/api/public/cart/refresh-prices', ['items' => [[
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
        ]]])->assertOk()->assertJsonPath('items.0.available', false);
    }

    public function test_cart_refresh_does_not_price_a_missing_variant_by_its_product(): void
    {
        $product = $this->product();
        $variant = $this->variant($product);
        $variant->delete();

        $this->postJson('/api/public/cart/refresh-prices', ['items' => [[
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
        ]]])->assertOk()->assertJsonPath('items.0.available', false);
    }

    public function test_cart_refresh_keeps_active_variant_available(): void
    {
        $product = $this->product();
        $variant = $this->variant($product);

        $this->postJson('/api/public/cart/refresh-prices', ['items' => [[
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
        ]]])->assertOk()->assertJsonPath('items.0.available', true);
    }
}
