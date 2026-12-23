<?php

namespace Tests\Feature\Seo;

use App\Models\Category;
use App\Models\Color;
use App\Models\Image;
use App\Models\MailSetting;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SeoPage;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SeoTest extends TestCase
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

    private function product(array $attrs = []): Product
    {
        return Product::create(array_merge([
            'name' => 'Товар '.uniqid(), 'is_active' => true, 'stock_quantity' => 5, 'price' => 1000,
        ], $attrs));
    }

    private function category(array $attrs = []): Category
    {
        $category = new Category(array_merge(['name' => 'Раздел '.uniqid(), 'show_in_catalog_menu' => true], $attrs));
        $category->save();

        return $category;
    }

    public function test_page_texts_are_filled_and_unknown_page_returns_empty(): void
    {
        SeoPage::updateOrCreate(['path' => '/faq'], ['label' => 'FAQ', 'seo_title' => 'Заголовок', 'seo_description' => 'Описание']);

        $this->getJson('/api/public/seo/page?path=/faq')->assertOk()->assertJsonPath('data.seo_title', 'Заголовок');
        $this->getJson('/api/public/seo/page?path=/none')->assertOk()->assertJsonPath('data.seo_title', null);
        $this->getJson('/api/public/seo/page')->assertStatus(422);
    }

    public function test_sitemap_lists_only_open_products_and_categories(): void
    {
        $visible = $this->product(['stock_quantity' => 0]);
        $hidden = $this->product(['is_active' => false]);
        $inStock = $this->product();
        $open = $this->category();
        $open->products()->attach($inStock->id, ['position' => 1]);
        $empty = $this->category();
        $service = $this->category(['show_in_catalog_menu' => false]);
        $service->products()->attach($inStock->id, ['position' => 1]);

        $data = $this->getJson('/api/public/seo/sitemap')->assertOk()->json('data');
        $products = array_column($data['products'], 'slug');
        $categories = array_column($data['categories'], 'slug');

        $this->assertContains($visible->slug, $products);
        $this->assertNotContains($hidden->slug, $products);
        $this->assertContains($open->slug, $categories);
        $this->assertNotContains($empty->slug, $categories);
        $this->assertNotContains($service->slug, $categories);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $data['products'][0]['lastmod']);
    }

    public function test_stock_change_does_not_move_the_content_date(): void
    {
        $product = $this->product();
        Product::whereKey($product->id)->update(['content_updated_at' => '2026-01-01 00:00:00']);

        $product->refresh()->update(['stock_quantity' => 77]);
        $this->assertSame('2026-01-01', $product->fresh()->content_updated_at->toDateString());

        $product->refresh()->update(['description' => 'Новый текст']);
        $this->assertSame(now()->toDateString(), $product->fresh()->content_updated_at->toDateString());
    }

    public function test_photo_colour_is_known_and_compact_list_is_light(): void
    {
        $color = Color::create(['name' => 'Чёрный', 'code' => '#000000']);
        $product = $this->product(['has_variants' => true, 'description' => 'Длинное описание']);
        $variant = ProductVariant::create([
            'product_id' => $product->id, 'name' => 'S', 'sku' => uniqid(), 'code' => uniqid(),
            'price' => 1000, 'stock_quantity' => 5, 'is_active' => true, 'color_id' => $color->id,
        ]);
        foreach ([[Product::class, $product->id], [ProductVariant::class, $variant->id]] as [$type, $id]) {
            Image::create(['item_type' => $type, 'item_id' => $id, 'path' => 'seo_photo.webp', 'order' => 0, 'is_main' => true]);
        }

        $full = $this->getJson("/api/public/catalog/products/{$product->slug}")->assertOk()->json();
        $this->assertSame('Чёрный', $full['images'][0]['color']);
        $this->assertCount(1, $full['available_variants'][0]['images']);

        $category = $this->category();
        $category->products()->attach($product->id, ['position' => 1]);
        $item = $this->getJson("/api/public/catalog/products?compact=1&category_slug={$category->slug}")->assertOk()->json('data.0');
        $this->assertNull($item['description']);
        $this->assertNull($item['available_variants'][0]['images']);
        $this->assertSame('Чёрный', $item['main_image']['color']);
    }

    public function test_unknown_category_is_reported_as_null(): void
    {
        $this->getJson('/api/public/catalog/products?category_slug=net-takoi')->assertOk()->assertJsonPath('meta.category', null);
    }

    public function test_medium_fit_can_be_saved_and_filtered(): void
    {
        $product = $this->product(['fit_type' => 'medium']);

        $ids = collect($this->getJson('/api/public/catalog/products?fit_type=medium&per_page=100')->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($product->id));
    }

    public function test_admin_edits_page_texts_and_guest_cannot(): void
    {
        $page = SeoPage::updateOrCreate(['path' => '/faq'], ['label' => 'FAQ']);
        $this->putJson("/api/seo-pages/{$page->id}", ['seo_title' => 'X'])->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->putJson("/api/seo-pages/{$page->id}", ['seo_title' => 'Новый', 'seo_description' => ''])->assertOk();
        $this->assertSame('Новый', $page->fresh()->seo_title);
        $this->assertNull($page->fresh()->seo_description);
        $this->postJson('/api/seo-pages', ['path' => 'https://evil.ru/x', 'label' => 'X'])->assertStatus(422);
        $this->postJson('/api/seo-pages', ['path' => '/articles/new-'.uniqid(), 'label' => 'Статья'])->assertCreated();
    }

    public function test_category_update_without_seo_fields_keeps_texts(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $category = $this->category(['seo_title' => 'Заголовок']);

        $this->putJson("/api/categories/{$category->id}", ['name' => $category->name, 'product_ids' => []])->assertOk();
        $this->assertSame('Заголовок', $category->fresh()->seo_title);
        $this->putJson("/api/categories/{$category->id}", ['name' => $category->name, 'product_ids' => [], 'seo_title' => ''])->assertOk();
        $this->assertNull($category->fresh()->seo_title);
    }

    public function test_product_photo_alt_is_saved_for_product_and_variants(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $unit = \App\Models\Unit::first() ?? \App\Models\Unit::create(['name' => 'Штука', 'abbreviation' => 'шт']);
        $product = $this->product(['default_unit_id' => $unit->id]);
        $variant = ProductVariant::create([
            'product_id' => $product->id, 'name' => 'S', 'sku' => uniqid(), 'code' => uniqid(), 'price' => 1000, 'is_active' => true,
        ]);
        $foreign = $this->product();
        foreach ([[Product::class, $product->id], [ProductVariant::class, $variant->id], [Product::class, $foreign->id]] as [$type, $id]) {
            Image::create(['item_type' => $type, 'item_id' => $id, 'path' => 'seo.alt.webp', 'order' => 0, 'is_main' => true]);
        }

        $this->postJson("/api/products/update/{$product->id}", [
            'name' => $product->name, 'price' => 1000, 'type' => 'simple', 'default_unit_id' => $unit->id,
            'weight' => 1, 'length' => 1, 'width' => 1, 'height' => 1,
            'images' => ['seo.alt.webp'], 'seo_title' => 'SEO',
            'variants' => [['id' => $variant->id, 'local_uuid' => 'u1', 'name' => 'S', 'price' => 1000]],
            'variant_name_images_u1' => ['seo.alt.webp'],
            'image_alts' => json_encode(['seo.alt.webp' => ' Вид спереди ']),
        ])->assertOk();

        $this->assertSame('SEO', $product->fresh()->seo_title);
        $this->assertSame('Вид спереди', $product->images()->first()->alt);
        $this->assertSame('Вид спереди', $variant->images()->first()->alt);
        $this->assertNull($foreign->images()->first()->alt);
    }
}
