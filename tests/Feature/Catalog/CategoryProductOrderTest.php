<?php

namespace Tests\Feature\Catalog;

use App\Models\Category;
use App\Models\MailSetting;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Порядок товаров на витрине совпадает с порядком, расставленным в категории в админке. */
class CategoryProductOrderTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        MailSetting::create([
            'mailer' => 'smtp', 'host' => 'localhost', 'port' => 25,
            'username' => 'test', 'password' => 'secret', 'from_address' => 'test@example.com',
        ]);
    }

    private function product(int $displayOrder, array $attrs = []): Product
    {
        return Product::create($attrs + [
            'name' => 'Товар '.uniqid(), 'is_active' => true, 'stock_quantity' => 5,
            'price' => 1000, 'display_order' => $displayOrder,
        ]);
    }

    /** @return int[] */
    private function storefrontIds(Category $category, string $by = 'category_slug'): array
    {
        $value = $by === 'category_slug' ? $category->slug : $category->id;

        return array_column($this->getJson(
            "/api/public/catalog/products?per_page=100&compact=1&sort_by=display_order&sort_order=asc&{$by}={$value}"
        )->assertOk()->json('data'), 'id');
    }

    public function test_order_saved_in_admin_is_the_order_on_storefront(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $a = $this->product(1);
        $b = $this->product(2);
        $c = $this->product(0);
        $category = Category::create(['name' => 'Наборы '.uniqid(), 'show_in_catalog_menu' => true]);

        foreach ([[$b->id, $a->id, $c->id], [$c->id, $b->id, $a->id]] as $ids) {
            $this->putJson("/api/categories/{$category->id}", ['name' => $category->name, 'product_ids' => $ids])->assertOk();
            $this->assertSame($ids, $this->storefrontIds($category));
            $this->assertSame($ids, $this->storefrontIds($category, 'category_id'));
        }
    }

    public function test_coming_soon_category_is_still_filled_automatically(): void
    {
        $category = Category::create(['name' => 'Скоро '.uniqid(), 'is_coming_soon' => true]);
        $soldOut = $this->product(1, ['stock_quantity' => 0]);

        $this->assertContains($soldOut->id, $this->storefrontIds($category));
    }
}
