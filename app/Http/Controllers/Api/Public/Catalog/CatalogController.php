<?php

namespace App\Http\Controllers\Api\Public\Catalog;

use App\Helpers\PaginationHelper;
use App\Http\Controllers\Controller;
use App\Http\Resources\Public\ProductPublicResource;
use App\Models\Client;
use App\Models\Discount;
use App\Models\Product;
use App\Services\Catalog\CatalogService;
use App\Traits\ProductsTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class CatalogController extends Controller
{
    use ProductsTrait;

    protected CatalogService $catalogService;

    public function __construct(CatalogService $catalogService)
    {
        $this->catalogService = $catalogService;
    }

    /**
     * Получить категории для меню каталога
     * GET /api/public/catalog/menu-categories
     */
    public function menuCategories()
    {
        $categories = $this->catalogService->getCatalogMenuCategories();

        return response()->json([
            'success' => true,
            'data' => $categories,
        ]);
    }

    /**
     * Получить баннеры для главной страницы
     * GET /api/public/catalog/home-banners
     */
    public function homeBanners()
    {
        $banners = $this->catalogService->getHomeBanners();

        return response()->json([
            'success' => true,
            'data' => $banners,
        ]);
    }

    /**
     * Получить товары каталога с фильтрами
     * GET /api/public/catalog/products
     */
    public function products(Request $request)
    {
        // Собираем фильтры из запроса
        $filters = [
            'category_id' => $request->get('category_id'),
            'category_slug' => $request->get('category_slug'),
            'absorbency_level' => $request->get('absorbency_level'),
            'fit_type' => $request->get('fit_type'),
            'is_new' => $request->boolean('is_new'),
            'color_id' => $request->get('color_id'),
            'price_after' => $request->get('price_after'),
            'price_before' => $request->get('price_before'),
            'in_stock' => $request->boolean('in_stock'),
            'search' => $request->get('search'),
            'sort_by' => $request->get('sort_by', 'display_order'),
            'sort_order' => $request->get('sort_order', 'asc'),
        ];

        // Получаем query builder из сервиса
        $query = $this->catalogService->getProductsQuery($filters);

        // Пагинация
        $perPage = $request->get('per_page', 9);
        $products = $query->paginate($perPage);

        $customerType = $request->user('sanctum') instanceof Client
            ? Discount::CUSTOMER_TYPE_AUTHORIZED
            : Discount::CUSTOMER_TYPE_GUEST;

        // Применяем скидки (используем существующий trait)
        $this->applyDiscountsToCollection($products->getCollection(), $customerType);

        $category = null;
        if (!empty($filters['category_slug'])) {
            $category = $this->catalogService->getCategoryBySlug($filters['category_slug']);
        }

        return [
            'success' => true,
            'data' => ProductPublicResource::collection($products->items()),
            'meta' => array_merge(
                PaginationHelper::formatShopFron($products),
                [
                    'category' => $category ? [
                        'id' => $category->id,
                        'name' => $category->name,
                        'slug' => $category->slug,
                        'seo_title' => $category->seo_title,
                        'seo_description' => $category->seo_description,
                        // Служебные категории открываются по ссылке, но в поиск не идут.
                        'is_public' => $category->isPublicOnStorefront(),
                    ] : null,
                ]
            )
        ];
    }


    public function getProduct(string $slug): ProductPublicResource
    {
        $product = Product::query()
            ->where('is_active', true)
            ->where(function ($query) use ($slug) {
                $query->where('slug', $slug)
                    ->orWhere('uuid', $slug);
            })
            ->firstOrFail();

        $customerType = request()->user('sanctum') instanceof Client
            ? Discount::CUSTOMER_TYPE_AUTHORIZED
            : Discount::CUSTOMER_TYPE_GUEST;

        $this->applyDiscountToProduct($product, $customerType);

        $product->load(['variants.images', 'variants.table_color']);
        $reviews = $product->reviews()->visibleOnStorefront()
            ->selectRaw('COUNT(*) as total, AVG(rating) as average')->toBase()->first();
        if ($reviews && $reviews->total > 0) {
            $product->storefront_reviews_count = $reviews->total;
            $product->storefront_reviews_avg = $reviews->average;
        }
        if ($product->relationLoaded('variants')) {
            foreach ($product->variants as $variant) {
                $this->applyDiscountToProduct($variant, $customerType);
            }
        }


        return ProductPublicResource::make($product);
    }

}
