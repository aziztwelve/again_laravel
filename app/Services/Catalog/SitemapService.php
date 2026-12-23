<?php

namespace App\Services\Catalog;

use App\Models\Category;
use App\Models\Product;
use App\Models\SeoPage;
use Illuminate\Support\Carbon;

/**
 * Данные для /sitemap.xml витрины: только открытые страницы с датой изменения содержимого.
 */
class SitemapService
{
    /** Служебный товар для проверки оплаты: его иногда включают на время теста. */
    private const EXCLUDED_PRODUCT_SLUGS = ['testovaya-oplata-5'];

    public function __construct(private readonly CatalogService $catalogService)
    {
    }

    public function data(): array
    {
        return [
            'products' => Product::query()
                ->where('is_active', true)
                ->whereNotNull('slug')
                ->where('slug', '!=', '')
                ->whereNotIn('slug', self::EXCLUDED_PRODUCT_SLUGS)
                ->orderBy('display_order')
                ->orderBy('id')
                ->get(['id', 'slug', 'content_updated_at', 'created_at'])
                ->map(fn (Product $product) => [
                    'slug' => $product->slug,
                    'lastmod' => $this->date($product->content_updated_at ?? $product->created_at),
                ])->all(),
            'categories' => $this->categories(),
            'pages' => SeoPage::query()->orderBy('id')->get(['path', 'updated_at'])
                ->map(fn (SeoPage $page) => [
                    'path' => $page->path,
                    'lastmod' => $this->date($page->updated_at),
                ])->all(),
        ];
    }

    private function categories(): array
    {
        return Category::query()
            ->orderBy('id')
            ->get()
            ->filter(fn (Category $category) => $category->isPublicOnStorefront())
            ->map(function (Category $category) {
                $products = $this->catalogService
                    ->getProductsQuery(['category_slug' => $category->slug])
                    ->setEagerLoads([])
                    ->get();

                return $products->isEmpty() ? null : [
                    'slug' => $category->slug,
                    'lastmod' => $this->date($products->max('content_updated_at')),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    private function date(mixed $value): ?string
    {
        return $value ? Carbon::parse($value)->toDateString() : null;
    }
}
