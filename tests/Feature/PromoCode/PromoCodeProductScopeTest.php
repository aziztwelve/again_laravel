<?php

namespace Tests\Feature\PromoCode;

use App\Models\Product;
use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Промокод «Конкретные товары» действует только на выбранные товары. Раньше флаг applies_to_all_products
 * оставался включённым от прежнего типа «все товары» (форма админки его не присылает), и список товаров
 * игнорировался (Promo_BIRTHDAY, irena, doc233).
 */
class PromoCodeProductScopeTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Sanctum::actingAs(User::factory()->create());
    }

    private function product(): Product
    {
        return Product::create([
            'name' => 'Scope '.uniqid(), 'slug' => 'scope-'.uniqid(), 'price' => 100, 'currency' => 'RUB',
            'is_active' => true, 'has_variants' => false, 'stock_quantity' => 10,
        ]);
    }

    private function payload(array $override = []): array
    {
        return array_merge([
            'code' => 'SCOPE'.strtoupper(uniqid()),
            'discount_amount' => 500,
            'discount_type' => 'fixed',
            'discount_behavior' => 'stack',
            'is_unlimited' => true,
            'is_active' => true,
            'customer_type' => 'all',
            'applies_to_all_clients' => true,
        ], $override);
    }

    /** Промокод в состоянии Promo_BIRTHDAY: создан командой как «все товары», позже тип сменили на «конкретные». */
    private function legacyTemplate(): PromoCode
    {
        return PromoCode::create([
            'code' => 'LEGACY'.strtoupper(uniqid()), 'discount_amount' => 500, 'discount_type' => 'fixed',
            'is_active' => true, 'type' => 'specific', 'applies_to_all_products' => true, 'applies_to_all_clients' => false,
            'template_type' => 'birthday',
        ]);
    }

    public function test_creating_a_specific_promo_applies_only_to_the_chosen_products(): void
    {
        $chosen = $this->product();
        $other = $this->product();

        $id = $this->postJson('/api/promo-codes', $this->payload([
            'type' => 'specific',
            'products_with_variants' => [$chosen->id => []],
        ]))->assertCreated()->json('data.id');

        $promo = PromoCode::findOrFail($id);
        $this->assertFalse((bool) $promo->applies_to_all_products);
        $this->assertTrue($promo->isApplicableToProduct($chosen->id));
        $this->assertFalse($promo->isApplicableToProduct($other->id));
    }

    public function test_switching_a_legacy_promo_to_chosen_products_stops_it_applying_to_everything(): void
    {
        $promo = $this->legacyTemplate();
        $chosen = $this->product();
        $other = $this->product();
        $this->assertTrue($promo->isApplicableToProduct($other->id), 'до правки промокод действует на все товары');

        $this->putJson("/api/promo-codes/{$promo->id}", $this->payload([
            'code' => $promo->code,
            'type' => 'specific',
            'template_type' => 'birthday',
            'products_with_variants' => [$chosen->id => []],
        ]))->assertOk();

        $promo->refresh();
        $this->assertFalse((bool) $promo->applies_to_all_products);
        $this->assertTrue($promo->isApplicableToProduct($chosen->id));
        $this->assertFalse($promo->isApplicableToProduct($other->id));
        $this->assertSame('birthday', $promo->template_type);
    }

    public function test_switching_to_all_products_turns_the_flag_on(): void
    {
        $promo = PromoCode::create([
            'code' => 'ALL'.strtoupper(uniqid()), 'discount_amount' => 10, 'discount_type' => 'percentage', 'is_active' => true,
            'type' => 'specific', 'applies_to_all_products' => false, 'applies_to_all_clients' => true,
        ]);
        $promo->products()->attach($this->product()->id, ['product_variant_id' => null]);

        $this->putJson("/api/promo-codes/{$promo->id}", $this->payload(['code' => $promo->code, 'type' => 'all']))->assertOk();

        $this->assertTrue((bool) $promo->refresh()->applies_to_all_products);
        $this->assertTrue($promo->isApplicableToProduct($this->product()->id));
    }

    public function test_specific_promo_without_any_product_is_rejected(): void
    {
        $this->postJson('/api/promo-codes', $this->payload(['type' => 'specific']))
            ->assertUnprocessable()->assertJsonValidationErrors('products_with_variants');

        $promo = PromoCode::create([
            'code' => 'EMPTY'.strtoupper(uniqid()), 'discount_amount' => 10, 'discount_type' => 'percentage', 'is_active' => true,
            'type' => 'all', 'applies_to_all_products' => true, 'applies_to_all_clients' => true,
        ]);
        $this->putJson("/api/promo-codes/{$promo->id}", $this->payload(['code' => $promo->code, 'type' => 'specific']))
            ->assertUnprocessable()->assertJsonValidationErrors('products_with_variants');

        $this->assertTrue((bool) $promo->refresh()->applies_to_all_products, 'отказ не меняет промокод');
    }

    public function test_resaving_a_specific_promo_keeps_its_linked_products(): void
    {
        $promo = $this->legacyTemplate();
        $linked = $this->product();
        $promo->products()->attach($linked->id, ['product_variant_id' => null]);

        // Правка без выбора товаров (например, смена описания): привязанные товары остаются.
        $this->putJson("/api/promo-codes/{$promo->id}", $this->payload(['code' => $promo->code, 'type' => 'specific', 'description' => 'Новое']))->assertOk();

        $promo->refresh();
        $this->assertFalse((bool) $promo->applies_to_all_products);
        $this->assertSame(1, $promo->products()->count());
        $this->assertTrue($promo->isApplicableToProduct($linked->id));
        $this->assertFalse($promo->isApplicableToProduct($this->product()->id));
    }

    public function test_products_endpoint_returns_linked_products_regardless_of_the_flag(): void
    {
        $promo = $this->legacyTemplate();
        $linked = $this->product();
        $promo->products()->attach($linked->id, ['product_variant_id' => null]);

        $ids = collect($this->getJson("/api/promo-code-products/products/{$promo->id}?withVariants=1")->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$linked->id], $ids);
    }
}
