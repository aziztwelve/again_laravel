<?php

namespace Tests\Feature\Discounts;

use App\Console\Commands\CheckDiscountsValidity;
use App\Models\Discount;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Товары у других скидок забирает только скидка, которая действует прямо сейчас. 23.12.2026 сохранение выключенной
 * скидки «Ко всем товарам» сняло с товаров все рабочие скидки, и сайт показывал полные цены.
 */
class DiscountProductOwnershipTest extends TestCase
{
    use DatabaseTransactions;

    private Product $product;

    private ProductVariant $variant;

    private int $workingId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-09-20 12:00:00'));
        Sanctum::actingAs(User::factory()->create());

        $this->product = Product::create(['name' => 'Товар '.uniqid(), 'price' => 1000, 'is_active' => true]);
        $this->variant = ProductVariant::create(['product_id' => $this->product->id, 'name' => 'M', 'price' => 1000, 'is_active' => true]);
        $this->workingId = $this->store(['starts_at' => '2026-09-01T00:00:00']);
        $this->assertCurrent($this->workingId);
    }

    private function payload(array $data): array
    {
        return array_merge([
            'name' => 'Скидка '.uniqid(), 'type' => 'fixed', 'value' => 100, 'is_active' => true, 'customer_type' => 'all',
            'starts_at' => '2026-09-20T00:00:00', 'ends_at' => '2026-09-30T23:59:59', 'is_unlimited' => false,
            'discount_type' => 'specific', 'products' => [$this->product->id],
        ], $data);
    }

    private function store(array $data): int
    {
        return $this->postJson('/api/discounts', $this->payload($data))->assertCreated()->json('discount.id');
    }

    private function assertCurrent(?int $id, string $message = ''): void
    {
        $this->assertSame($id, $this->product->fresh()->discount()?->id, 'товар '.$message);
        $this->assertSame($id, $this->variant->fresh()->discount()?->id, 'вариант '.$message);
    }

    public function test_discount_that_does_not_act_now_leaves_products_to_the_working_one(): void
    {
        $cases = [
            'выключенная' => ['is_active' => false],
            'выключенная на все товары' => ['is_active' => false, 'discount_type' => 'all'],
            'скрытая' => ['customer_type' => 'hidden'],
            'скрытая на все товары' => ['customer_type' => 'hidden', 'discount_type' => 'all'],
            'будущая' => ['starts_at' => '2026-09-25T10:00:00'],
            'законченная' => ['starts_at' => '2026-09-10T00:00:00', 'ends_at' => '2026-09-15T00:00:00'],
        ];

        foreach ($cases as $name => $data) {
            $id = $this->store($data);
            $this->assertCurrent($this->workingId, $name.' после создания');
            $this->assertTrue(Discount::find($id)->products->contains($this->product->id), $name.' сохранила свои товары');

            // Повторное сохранение идёт через другой метод контроллера.
            $this->putJson("/api/discounts/{$id}", $this->payload($data))->assertOk();
            $this->assertCurrent($this->workingId, $name.' после изменения');

            // Планировщик не должен включать созданную выключенной скидку, срок которой уже идёт.
            app(CheckDiscountsValidity::class)->handle();
            $this->assertCurrent($this->workingId, $name.' после планировщика');
        }
    }

    public function test_switched_off_discount_is_not_enabled_by_the_scheduler_right_after_creation(): void
    {
        $id = $this->store(['is_active' => false]);
        $copyId = $this->postJson("/api/discounts/{$this->workingId}/duplicate")->assertCreated()->json('discount.id');

        app(CheckDiscountsValidity::class)->handle();

        $this->assertFalse(Discount::find($id)->is_active);
        $this->assertFalse(Discount::find($copyId)->is_active);
        $this->assertCurrent($this->workingId);
    }

    public function test_switching_a_discount_on_takes_the_products(): void
    {
        $id = $this->store(['is_active' => false]);

        $this->putJson("/api/discounts/{$id}", $this->payload(['is_active' => true]))->assertOk();

        $this->assertCurrent($id);
        $this->assertFalse(Discount::find($this->workingId)->products->contains($this->product->id));
    }

    public function test_scheduled_discount_replaces_the_working_one_only_for_its_period(): void
    {
        $on = $this->store(['starts_at' => '2026-09-25T10:00:00', 'ends_at' => '2026-09-26T18:00:00']);

        // Менеджер тем временем пересохранил обычную скидку: запланированная не должна потерять товары.
        $this->putJson("/api/discounts/{$this->workingId}", $this->payload(['starts_at' => '2026-09-01T00:00:00']))->assertOk();

        foreach (['2026-09-25 09:59:00' => $this->workingId, '2026-09-25 10:01:00' => $on, '2026-09-26 18:01:00' => $this->workingId] as $at => $expected) {
            $this->travelTo(Carbon::parse($at));
            app(CheckDiscountsValidity::class)->handle();
            $this->assertCurrent($expected, $at);
        }
    }

    public function test_switched_off_discount_with_a_future_start_is_still_enabled_on_its_date(): void
    {
        $id = $this->store(['is_active' => false, 'starts_at' => '2026-09-25T10:00:00']);
        $this->assertCurrent($this->workingId);

        $this->travelTo(Carbon::parse('2026-09-25 10:01:00'));
        app(CheckDiscountsValidity::class)->handle();

        $this->assertCurrent($id);
    }
}
