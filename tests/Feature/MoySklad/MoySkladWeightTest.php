<?php

namespace Tests\Feature\MoySklad;

use App\Models\DeliveryServiceSetting;
use App\Services\MoySklad\ProductsAndVariantsSyncWithMoySkladService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class MoySkladWeightTest extends TestCase
{
    use DatabaseTransactions;

    public function test_moysklad_weight_is_stored_in_kilograms(): void
    {
        DeliveryServiceSetting::firstOrCreate(
            ['service_name' => 'moysklad'],
            ['token' => 'test-token'],
        );

        $service = app(ProductsAndVariantsSyncWithMoySkladService::class);
        $method = new \ReflectionMethod($service, 'extractWeight');

        $this->assertSame(0.5, $method->invoke($service, (object) ['weight' => 0.5]));
        $this->assertSame(0.117, $method->invoke($service, (object) ['weight' => 0.117]));
        $this->assertSame(0.117, $method->invoke($service, (object) ['weight' => 117]));
        $this->assertSame(0.0, $method->invoke($service, (object) []));
    }

    public function test_moysklad_uses_second_price_as_regular_price_with_discount_price_fallback(): void
    {
        DeliveryServiceSetting::firstOrCreate(
            ['service_name' => 'moysklad'],
            ['token' => 'test-token'],
        );

        $service = app(ProductsAndVariantsSyncWithMoySkladService::class);
        $method = new \ReflectionMethod($service, 'extractPrice');

        $this->assertSame(2490.0, $method->invoke($service, [
            (object) ['value' => 199000],
            (object) ['value' => 249000],
        ]));
        $this->assertSame(1990.0, $method->invoke($service, [
            (object) ['value' => 199000],
            (object) ['value' => 0],
        ]));
    }

    public function test_product_and_variant_keep_weight_in_kilograms(): void
    {
        $this->assertSame('0.500', (new \App\Models\Product())->fill(['weight' => '0.5'])->weight);
        $this->assertSame('0.233', (new \App\Models\Product())->fill(['weight' => '233'])->weight);
        $this->assertNull((new \App\Models\Product())->fill(['weight' => null])->weight);
        $this->assertSame(0.068, (new \App\Models\ProductVariant())->fill(['weight' => 68])->weight);
    }

    public function test_yandex_place_weight_is_sent_in_grams(): void
    {
        $builder = app(\App\Services\Delivery\Yandex\PayloadBuilder::class);
        $place = (new \ReflectionMethod($builder, 'place'))->invoke($builder, [
            ['weight' => 0.117, 'quantity' => 2],
            ['weight' => 200, 'quantity' => 1],
            ['quantity' => 1],
        ], 'place-1');

        $this->assertSame(934, $place['physical_dims']['weight_gross']);
    }
}
