<?php

namespace Tests\Feature\Catalog;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Колонка «Порядок» в списке товаров: товар встаёт ровно на указанное место. */
class ProductDisplayOrderTest extends TestCase
{
    use DatabaseTransactions;

    /** @var array<string, Product> */
    private array $products = [];

    protected function setUp(): void
    {
        parent::setUp();
        Product::query()->update(['is_active' => false]);
        foreach (['new' => 0, 'a' => 1, 'b' => 2, 'c' => 3] as $key => $order) {
            $this->products[$key] = Product::create([
                'name' => "Товар {$key} ".uniqid(), 'is_active' => true, 'stock_quantity' => 5,
                'price' => 1000, 'display_order' => $order,
            ]);
        }
        Sanctum::actingAs(User::factory()->create());
    }

    private function move(string $key, int $order): void
    {
        $this->postJson("/api/products/order/{$this->products[$key]->id}/order", ['display_order' => $order])->assertOk();
    }

    /** @return array<string, int> */
    private function orders(): array
    {
        return array_map(fn (Product $p) => (int) $p->fresh()->display_order, $this->products);
    }

    public function test_new_product_is_inserted_first(): void
    {
        $this->move('new', 1);
        $this->assertSame(['new' => 1, 'a' => 2, 'b' => 3, 'c' => 4], $this->orders());
    }

    public function test_new_product_is_inserted_in_the_middle_and_at_the_end(): void
    {
        $this->move('new', 3);
        $this->assertSame(['new' => 3, 'a' => 1, 'b' => 2, 'c' => 4], $this->orders());

        $this->products['new']->fresh()->update(['display_order' => 0]);
        $this->move('new', 5);
        $this->assertSame(['new' => 5, 'a' => 1, 'b' => 2, 'c' => 4], $this->orders());
    }

    public function test_placed_products_move_as_before(): void
    {
        $this->move('c', 1);
        $this->assertSame(['new' => 0, 'a' => 2, 'b' => 3, 'c' => 1], $this->orders());

        $this->move('c', 3);
        $this->assertSame(['new' => 0, 'a' => 1, 'b' => 2, 'c' => 3], $this->orders());
    }
}
