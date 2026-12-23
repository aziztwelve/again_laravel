<?php

namespace App\Http\Controllers\Api\Admin;

use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Http\Requests\DiscountRequest;
use App\Http\Resources\DiscountResource;
use App\Models\Category;
use App\Models\CategoryProduct;
use App\Models\Discount;
use App\Models\Product;
use App\Models\ProductVariant;
use Carbon\Carbon;
use Illuminate\Http\Request;

class DiscountController extends Controller
{


    public function index(Request $request)
    {
        $perPage = $request->get('per_page', $request->get('per_page') ?? 15);

        $discounts = Discount
            ::with(['categories', 'products', 'productVariants'])
            ->orderBy('priority');

        if ($request->get('name')) {
            $discounts->where('name', 'like', "%{$request->get("name")}%");
        }

        if ($request->get('type')) {
            $discounts->where('type', $request->get('type'));
        }

        if ($request->get('discount_type')) {
            $discounts->where('discount_type', $request->get('discount_type'));
        }

        $discounts = $discounts->paginate($perPage);

        return response()->json([
            'data' => DiscountResource::collection($discounts),
            'meta' => [
                'current_page' => $discounts->currentPage(),
                'per_page' => $discounts->perPage(),
                'total' => $discounts->total(),
                'last_page' => $discounts->lastPage(),
            ],
        ]);
    }



    public function store(DiscountRequest $request)
    {
        $validated = $request->validated();

        // Скидку создали выключенной, а её срок уже идёт: без этой отметки планировщик включил бы её через минуту.
        // Выключенная скидка с будущим началом, как и раньше, включится сама в день начала.
        $startsLater = ! empty($validated['starts_at']) && Carbon::parse($validated['starts_at'])->isFuture();
        if (array_key_exists('is_active', $validated) && ! $validated['is_active'] && ! $startsLater) {
            $validated['is_manually_disabled'] = true;
        }

        $discount = Discount::create($validated);

        if ($request->discount_type === 'specific') {
            if ($request->has('products')) {
                $this->reassignProductsToDiscount($request->products, $discount);

                if ($request->has('product_variants') && count($request->get('product_variants')) >= 1) {
                    $this->reassignVariantsToDiscount($request->product_variants, $discount);
                } else {
                    $productVariantIds = ProductVariant
                        ::whereNull('deleted_at')
                        ->whereIn('product_id', $request->products)
                        ->pluck('id')
                        ->toArray();

                    $this->reassignVariantsToDiscount($productVariantIds, $discount);
                }
            }
        } elseif ($request->discount_type === 'category') {
            if ($request->has('categories')) {
                $discount->categories()->attach($request->categories);

                $productIds = CategoryProduct
                    ::whereIn('category_id', $request->get('categories'))
                    ->pluck('product_id')->unique()->toArray();

                $variantIds = ProductVariant
                    ::whereIn('product_id', $productIds)
                    ->pluck('id')
                    ->toArray();

                $this->reassignProductsToDiscount($productIds, $discount);
                $this->reassignVariantsToDiscount($variantIds, $discount);
            }

        } elseif ($request->discount_type === 'all') {
            $allProductIds = Product::pluck('id')->toArray();
            $allVariantIds = ProductVariant::pluck('id')->toArray();

            $this->reassignProductsToDiscount($allProductIds, $discount);
            $this->reassignVariantsToDiscount($allVariantIds, $discount);

        }

        return response()->json([
            'message' => 'Скидка успешно создана',
            'discount' => new DiscountResource($discount),
        ], 201);
    }

    public function update(DiscountRequest $request, Discount $discount)
    {
        $validated = $request->validated();

        // Выключение из админки — осознанная ручная пауза. Планировщик может
        // запускать только скидки, оставленные в режиме автозапуска по датам.
        if (array_key_exists('is_active', $validated)) {
            $validated['is_manually_disabled'] = ! (bool) $validated['is_active'];
        }

        $wasActive = (bool) $discount->is_active;
        $discount->update($validated);

        if ($wasActive !== (bool) $discount->is_active) {
            Log::info('Discount toggled from admin', [
                'discount_id' => $discount->id,
                'name' => $discount->name,
                'is_active' => $discount->is_active,
                'user_id' => auth()->id(),
            ]);
        }

        $discount->categories()->sync([]);
        $discount->products()->sync([]);
        $discount->productVariants()->sync([]);

        if ($request->discount_type === 'specific') {
            if ($request->has('products')) {
                $this->reassignProductsToDiscount($request->products, $discount);

                if ($request->has('product_variants') && count($request->get('product_variants')) >= 1) {
                    $this->reassignVariantsToDiscount($request->product_variants, $discount);
                } else {
                    $productVariantIds = ProductVariant
                        ::whereNull('deleted_at')
                        ->whereIn('product_id', $request->products)
                        ->pluck('id')
                        ->toArray();

                    $this->reassignVariantsToDiscount($productVariantIds, $discount);
                }
            }


        } elseif ($request->discount_type === 'category') {
            if ($request->has('categories')) {
                $discount->categories()->attach($request->categories);


                $productIds = CategoryProduct
                    ::whereIn('category_id', $request->get('categories'))
                    ->pluck('product_id')->unique()->toArray();

                $variantIds = ProductVariant
                    ::whereIn('product_id', $productIds)
                    ->pluck('id')
                    ->toArray();

                $this->reassignProductsToDiscount($productIds, $discount);
                $this->reassignVariantsToDiscount($variantIds, $discount);
            }

        } elseif ($request->discount_type === 'all') {
            $allProductIds = Product::pluck('id')->toArray();
            $allVariantIds = ProductVariant::pluck('id')->toArray();

            $this->reassignProductsToDiscount($allProductIds, $discount);
            $this->reassignVariantsToDiscount($allVariantIds, $discount);

        }

        return response()->json([
            'message' => 'Скидка успешно обновлена',
            'discount' => new DiscountResource($discount->load(['categories', 'products', 'productVariants'])),
        ]);
    }

    /**
     * Привязать товары к скидке. Товары у других скидок забирает только скидка, которая действует прямо сейчас,
     * и только у тех, что тоже действуют. Выключенная, скрытая, будущая и законченная скидка лишь привязывается:
     * 23.12.2026 сохранение выключенной скидки «Ко всем товарам» сняло с товаров все рабочие скидки сайта.
     */
    private function reassignProductsToDiscount(array $productIds, Discount $discount): void
    {
        if ($discount->isActingNow()) {
            Discount::activeNow()->whereKeyNot($discount->id)->whereHas('products', function ($query) use ($productIds) {
                $query->whereIn('products.id', $productIds);
            })->get()->each(function ($oldDiscount) use ($productIds) {
                $oldDiscount->products()->detach($productIds);
            });
        }

        $discount->products()->attach($productIds);
    }

    /** То же для вариантов, см. {@see reassignProductsToDiscount}. */
    private function reassignVariantsToDiscount(array $variantIds, Discount $discount): void
    {
        if ($discount->isActingNow()) {
            Discount::activeNow()->whereKeyNot($discount->id)->whereHas('productVariants', function ($query) use ($variantIds) {
                $query->whereIn('product_variants.id', $variantIds);
            })->get()->each(function ($oldDiscount) use ($variantIds) {
                $oldDiscount->productVariants()->detach($variantIds);
            });
        }

        $discount->productVariants()->attach($variantIds);
    }

    public function destroy(Discount $discount)
    {
        $discount->delete();

        return response()->json([
            'message' => 'Скидка успешно удалена',
        ]);
    }

    /**
     * Создать копию скидки вместе со связями (товары, варианты, категории).
     * Копия создаётся неактивной, чтобы не влиять на текущее ценообразование
     * до того, как администратор её проверит и включит вручную.
     */
    public function duplicate(Discount $discount)
    {
        $copy = $discount->replicate();
        $copy->name = $this->buildCopyName($discount->name);
        $copy->is_active = false;
        $copy->is_manually_disabled = true; // иначе планировщик включит копию через минуту
        $copy->save();

        // Копируем полиморфные связи как есть (attach сам проставит discountable_type).
        $productIds = $discount->products()->pluck('products.id')->all();
        $variantIds = $discount->productVariants()->pluck('product_variants.id')->all();
        $categoryIds = $discount->categories()->pluck('categories.id')->all();

        if (!empty($productIds)) {
            $copy->products()->attach($productIds);
        }
        if (!empty($variantIds)) {
            $copy->productVariants()->attach($variantIds);
        }
        if (!empty($categoryIds)) {
            $copy->categories()->attach($categoryIds);
        }

        $copy->load(['categories', 'products']);

        return response()->json([
            'message' => 'Копия скидки создана',
            'discount' => new DiscountResource($copy),
        ], 201);
    }

    /**
     * Формирует имя для копии: «Название (копия)», «Название (копия 2)» и т.д.
     */
    private function buildCopyName(?string $name): string
    {
        $base = trim((string) $name);
        if ($base === '') {
            $base = 'Скидка';
        }

        $candidate = $base . ' (копия)';
        $i = 2;
        while (Discount::where('name', $candidate)->exists()) {
            $candidate = $base . ' (копия ' . $i . ')';
            $i++;
        }

        return $candidate;
    }
}
