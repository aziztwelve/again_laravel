<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\PromoCode;
use App\Services\PromoCode\PromoCodeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PromoCodeController extends Controller
{

    protected $promoCodeService;

    public function __construct(
        PromoCodeService $promoService
    )
    {
        $this->promoCodeService = $promoService;
    }

    public function index(Request $request)
    {
        // Сегменты нужны списку админки (колонка «Сегмент»). Колонки с префиксом таблицы: в pivot-таблице
        // promo_code_segment тоже есть id, и без префикса запрос был бы неоднозначным.
        $query = PromoCode::query()->with('segments:segments.id,segments.name,segments.is_active');

        if ($request->filled('code')) {
            $query->where('code', 'like', '%' . $request->code . '%');
        }


        if ($request->filled('is_active')) {
            $isActive = filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if (!is_null($isActive)) {
                $query->where('is_active', $isActive);
            }
        }

        // Только действующие сейчас (для выпадающих списков: просроченные
        // и ещё не начавшиеся промокоды там не нужны).
        if ($request->boolean('valid')) {
            $query->where(function ($q) {
                $q->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>=', now());
            });
        }

        // Необязательная сортировка (по умолчанию порядок не меняется).
        // code — название промокода (сортировка в списке админки по названию).
        if (in_array($request->get('sort_by'), ['id', 'created_at', 'code'], true)) {
            $query->orderBy(
                $request->get('sort_by'),
                $request->get('sort_order') === 'desc' ? 'desc' : 'asc'
            );
        }

        // Пагинация (по умолчанию 15 на страницу)
        $perPage = $request->get('per_page', 15);
        $promos = $query->paginate($perPage);


        return response()->json([
            'success' => true,
            'data' => $promos->items(),
            'meta' => [
                'current_page' => $promos->currentPage(),
                'last_page' => $promos->lastPage(),
                'per_page' => $promos->perPage(),
                'total' => $promos->total(),
            ]
        ]);
    }


    public function store(Request $request)
    {
        $validated = $request->validate([
            'code' => 'required|string|unique:promo_codes,code',
            'description' => 'nullable|string|max:500',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'discount_amount' => 'required|numeric|min:0',
            'discount_type' => 'required|in:percentage,fixed',
            'discount_behavior' => 'required|in:replace,stack,skip',
            'starts_at' => 'nullable|date',
//            'expires_at' => 'nullable|date|after_or_equal:starts_at',

            'expires_at' => [
                'nullable',
                'date',
                'after_or_equal:starts_at',
                \Illuminate\Validation\Rule::requiredIf(fn() => !$request->boolean('is_unlimited', false)),
            ],
            'is_unlimited' => 'sometimes|boolean',

            'max_uses' => 'nullable|integer|min:1',
            'once_per_client' => 'boolean',
            'min_order_amount' => 'nullable|numeric|min:0|max:99999999',
            'is_active' => 'boolean',
            'customer_type' => 'nullable|in:authorized,guest,all,hidden',
            'client_ids' => [
                'nullable',
                'array',
                \Illuminate\Validation\Rule::prohibitedIf(
                    fn () => $request->input('customer_type') === PromoCode::CUSTOMER_TYPE_GUEST
                ),
            ],
            'client_ids.*' => 'exists:clients,id',
            'applies_to_all_products' => 'boolean',
            'applies_to_all_clients' => [
                'boolean',
                \Illuminate\Validation\Rule::requiredIf(
                    fn () => $request->input('customer_type') === PromoCode::CUSTOMER_TYPE_GUEST
                ),
                \Illuminate\Validation\Rule::when(
                    $request->input('customer_type') === PromoCode::CUSTOMER_TYPE_GUEST,
                    ['accepted']
                ),
            ],

            'products_with_variants' => 'nullable',


            'template_type' => 'nullable|in:regular,birthday',
            'type' => 'nullable|in:all,specific',
        ], $this->validationMessages(), $this->validationAttributes());

        // Обработка загрузки изображения
        if ($request->hasFile('image')) {
            $imagePath = $request->file('image')->store('promo_codes', 'public');
            $validated['image'] = $imagePath;
        }

        $validated = $this->alignAppliesToAllProducts($validated);
        $this->rejectOncePerClientForGuests($validated);

        $promo = PromoCode::create($validated);


        if (!empty($validated['products_with_variants'])) {
            foreach ($validated['products_with_variants'] as $productId => $variantIds) {
                if (empty($variantIds)) {
                    $promo->products()->attach([
                        $productId => ['product_variant_id' => null]
                    ]);
                } else {
                    foreach ($variantIds as $variantId) {
                        $promo->products()->attach([
                            $productId => ['product_variant_id' => $variantId]
                        ]);
                    }
                }
            }
        }


        // Привязка к конкретным клиентам, если указаны
        if (!empty($validated['client_ids'])) {
            $promo->clients()->attach($validated['client_ids']);
        }


        // Загружаем промокод с клиентами для ответа
        $promo->load('clients');

        return response()->json([
            'success' => true,
            'message' => 'Промокод создан',
            'data' => $promo,
        ], 201);
    }

    public function update(Request $request, PromoCode $promoCode)
    {
        $validated = $request->validate([
            'code' => 'required|string|unique:promo_codes,code,' . $promoCode->id,
            'description' => 'nullable|string|max:500',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'discount_amount' => 'required|numeric|min:0',
            'discount_type' => 'required|in:percentage,fixed',
            'discount_behavior' => 'required|in:replace,stack,skip',
            'starts_at' => 'nullable|date',
//            'expires_at' => 'nullable|date|after_or_equal:starts_at',

            'expires_at' => [
                'nullable',
                'date',
                'after_or_equal:starts_at',
                \Illuminate\Validation\Rule::requiredIf(fn() => !$request->boolean('is_unlimited', false)),
            ],

            'is_unlimited' => 'sometimes|boolean',
            'max_uses' => 'nullable|integer|min:1',
            'once_per_client' => 'boolean',
            'min_order_amount' => 'nullable|numeric|min:0|max:99999999',
            'is_active' => 'boolean',
            'customer_type' => 'nullable|in:authorized,guest,all,hidden',
            'client_ids' => [
                'nullable',
                'array',
                \Illuminate\Validation\Rule::prohibitedIf(
                    fn () => $request->input('customer_type', $promoCode->customer_type) === PromoCode::CUSTOMER_TYPE_GUEST
                ),
            ],
            'client_ids.*' => 'exists:clients,id',
            'applies_to_all_products' => 'boolean',
            'applies_to_all_clients' => [
                'boolean',
                \Illuminate\Validation\Rule::requiredIf(
                    fn () => $request->input('customer_type', $promoCode->customer_type) === PromoCode::CUSTOMER_TYPE_GUEST
                ),
                \Illuminate\Validation\Rule::when(
                    $request->input('customer_type', $promoCode->customer_type) === PromoCode::CUSTOMER_TYPE_GUEST,
                    ['accepted']
                ),
            ],

            'products_with_variants' => 'nullable',
            'template_type' => 'nullable|in:regular,birthday',

            'type' => 'nullable|in:all,specific',
        ], $this->validationMessages(), $this->validationAttributes());

        // Обработка загрузки изображения
        if ($request->hasFile('image')) {
            // Удаляем старое изображение, если было
            if ($promoCode->image && \Storage::disk('public')->exists($promoCode->image)) {
                \Storage::disk('public')->delete($promoCode->image);
            }

            $imagePath = $request->file('image')->store('promo_codes', 'public');
            $validated['image'] = $imagePath;
        }

        $validated = $this->alignAppliesToAllProducts($validated, $promoCode->type, $promoCode->products()->exists());
        $this->rejectOncePerClientForGuests($validated, $promoCode);

        // Форма админки всегда присылает template_type (birthday/regular) и не знает про «red_envelope»: без этой
        // защиты первая же правка сертификата «Красного конверта» превратила бы его в обычный промокод и сняла бы
        // проверку «только привязанным клиентам».
        if ($promoCode->isRedEnvelope()) {
            unset($validated['template_type']);
        }

        $promoCode->update($validated);

        // Обновляем клиентов
        if (isset($validated['client_ids'])) {
            $promoCode->clients()->sync($validated['client_ids']);
        }

        if (!empty($validated['products_with_variants'])) {

            $promoCode->products()->detach(); // чистим старые связи

            foreach ($validated['products_with_variants'] as $productId => $variantIds) {
                // Если variantIds пустой массив, значит добавляем продукт без конкретного варианта
                if (empty($variantIds)) {
                    $promoCode->products()->attach([
                        $productId => ['product_variant_id' => null]
                    ]);
                } else {
                    foreach ($variantIds as $variantId) {
                        $promoCode->products()->attach([
                            $productId => ['product_variant_id' => $variantId]
                        ]);
                    }
                }
            }
        }


        $promoCode->load('clients');

        return response()->json([
            'success' => true,
            'message' => 'Промокод обновлён',
            'data' => $promoCode,
        ]);
    }

    /**
     * `type` («все товары» / «конкретные») и `applies_to_all_products` исторически дублируют друг друга, а при проверке
     * промокода «все товары» значит «type = all ИЛИ флаг включён». Форма админки флаг не присылает, поэтому
     * при смене типа на «конкретные товары» старый флаг оставался включённым, и промокод действовал на все товары
     * независимо от списка (Promo_BIRTHDAY, irena, doc233). Флаг теперь всегда выводится из типа.
     *
     * «Конкретные товары» без единого товара не сохраняем: такой промокод не подошёл бы ни к одному товару.
     *
     * @param  array  $validated  проверенные данные запроса
     * @param  string|null  $currentType  тип промокода до правки (при создании null)
     * @param  bool  $hasLinkedProducts  есть ли у промокода уже привязанные товары
     */
    private function alignAppliesToAllProducts(array $validated, ?string $currentType = null, bool $hasLinkedProducts = false): array
    {
        $type = $validated['type'] ?? null;

        if ($type !== null) {
            $validated['applies_to_all_products'] = $type === 'all';
        }

        if (($type ?? $currentType) === 'specific' && empty($validated['products_with_variants']) && ! $hasLinkedProducts) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'products_with_variants' => 'Выберите товары, на которые действует промокод, или выберите «Все товары».',
            ]);
        }

        return $validated;
    }

    /** «1 раз на пользователя» требует входа в аккаунт, а гостевой промокод действует только без него. */
    private function rejectOncePerClientForGuests(array $validated, ?PromoCode $current = null): void
    {
        $audience = $validated['customer_type'] ?? $current?->customer_type;
        $once = $validated['once_per_client'] ?? $current?->once_per_client;

        if ($once && $audience === PromoCode::CUSTOMER_TYPE_GUEST) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'once_per_client' => 'Опция «Один раз на пользователя» не работает с аудиторией «Гости»: гость не входит в аккаунт.',
            ]);
        }
    }

    public function destroy(PromoCode $promoCode)
    {
        // Удаляем изображение, если есть
        if ($promoCode->image && \Storage::disk('public')->exists($promoCode->image)) {
            \Storage::disk('public')->delete($promoCode->image);
        }

        $promoCode->delete();

        return response()->json([
            'success' => true,
            'message' => 'Промокод удалён'
        ]);
    }

    /**
     * Быстро скрывает до 50 промокодов: выставляет специальную аудиторию,
     * при которой код не показывается и не применяется покупателям.
     */
    public function hide(Request $request)
    {
        $validated = $request->validate([
            'promo_code_ids' => ['required', 'array', 'min:1', 'max:50'],
            'promo_code_ids.*' => ['integer', 'distinct', 'exists:promo_codes,id'],
        ]);

        $hiddenCount = PromoCode::query()
            ->whereIn('id', $validated['promo_code_ids'])
            ->where('customer_type', '!=', PromoCode::CUSTOMER_TYPE_HIDDEN)
            ->update(['customer_type' => PromoCode::CUSTOMER_TYPE_HIDDEN]);

        return response()->json([
            'success' => true,
            'message' => "Скрыто промокодов: {$hiddenCount}",
            'hidden_count' => $hiddenCount,
        ]);
    }

    /** Возвращает скрытые промокоды в стандартную аудиторию «Все пользователи». */
    public function show(Request $request)
    {
        $validated = $request->validate([
            'promo_code_ids' => ['required', 'array', 'min:1', 'max:50'],
            'promo_code_ids.*' => ['integer', 'distinct', 'exists:promo_codes,id'],
        ]);

        $shownCount = PromoCode::query()
            ->whereIn('id', $validated['promo_code_ids'])
            ->where('customer_type', PromoCode::CUSTOMER_TYPE_HIDDEN)
            ->update(['customer_type' => PromoCode::CUSTOMER_TYPE_ALL]);

        return response()->json([
            'success' => true,
            'message' => "Показано промокодов: {$shownCount}",
            'shown_count' => $shownCount,
        ]);
    }

    /**
     * Создать копию промокода вместе со связями (товары, клиенты, сегменты).
     * Код генерируется уникальным, изображение копируется в отдельный файл,
     * копия создаётся неактивной и со сброшенным счётчиком использований.
     */
    public function duplicate(PromoCode $promoCode)
    {
        $copy = $promoCode->replicate();
        $copy->code = $this->buildUniqueCode($promoCode->code);
        $copy->is_active = false;
        $copy->times_used = 0;

        // Копируем файл изображения, чтобы удаление одного промокода
        // не уносило картинку у второго (destroy() удаляет файл с диска).
        if ($promoCode->image && \Storage::disk('public')->exists($promoCode->image)) {
            $ext = pathinfo($promoCode->image, PATHINFO_EXTENSION);
            $newPath = 'promo_codes/' . \Illuminate\Support\Str::random(40) . ($ext ? '.' . $ext : '');
            \Storage::disk('public')->copy($promoCode->image, $newPath);
            $copy->image = $newPath;
        }

        $copy->save();

        // Товары (pivot хранит product_variant_id)
        $productPivots = [];
        foreach ($promoCode->products()->get() as $product) {
            $productPivots[] = [
                'product_id' => $product->id,
                'product_variant_id' => $product->pivot->product_variant_id ?? null,
            ];
        }
        foreach ($productPivots as $pivot) {
            $copy->products()->attach([
                $pivot['product_id'] => ['product_variant_id' => $pivot['product_variant_id']],
            ]);
        }

        // Клиенты
        $clientIds = $promoCode->clients()->pluck('clients.id')->all();
        if (!empty($clientIds)) {
            $copy->clients()->attach($clientIds);
        }

        // Сегменты (с сохранением auto_apply из pivot)
        $segmentSync = [];
        foreach ($promoCode->segments as $segment) {
            $segmentSync[$segment->id] = ['auto_apply' => $segment->pivot->auto_apply];
        }
        if (!empty($segmentSync)) {
            $copy->segments()->sync($segmentSync);
        }

        $copy->load('clients');

        return response()->json([
            'success' => true,
            'message' => 'Копия промокода создана',
            'data' => $copy,
        ], 201);
    }

    /**
     * Формирует уникальный код для копии: CODE-COPY, CODE-COPY-2 и т.д.
     */
    private function buildUniqueCode(?string $code): string
    {
        $base = trim((string) $code);
        if ($base === '') {
            $base = 'PROMO';
        }

        $candidate = $base . '-COPY';
        $i = 2;
        while (PromoCode::withTrashed()->where('code', $candidate)->exists()) {
            $candidate = $base . '-COPY-' . $i;
            $i++;
        }

        return $candidate;
    }


    public function validate(Request $request)
    {
        $request->validate([
            'code' => 'required|string',
            'client_id' => 'nullable|exists:clients,id',
            'product_ids' => 'nullable|array',
            'quantities' => 'nullable|array',
        ], $this->validationMessages(), $this->validationAttributes());

        $result = $this->promoCodeService->validatePromo($request);

        if (isset($result['error'])) {
            return $result['error'];
        }

        return response()->json($result);
    }


    public function getImage(Request $request)
    {
        $path = $request->get('path');

        if (!$path) {
            return response()->json(['message' => 'Path is required'], 400);
        }

        // Безопасно очистим путь, чтобы избежать directory traversal
        $cleanPath = basename($path);

        $filePath = storage_path("app/public/promo_codes/{$cleanPath}");

        if (!file_exists($filePath)) {
            $filePath = public_path('images/default.png');
        }

        return response()->file($filePath);
    }

    private function validationMessages(): array
    {
        return [
            'code.required' => 'Укажите промокод.',
            'code.string' => 'Промокод должен быть строкой.',
            'code.unique' => 'Такой промокод уже существует.',
            'description.string' => 'Описание должно быть строкой.',
            'description.max' => 'Описание не должно превышать 500 символов.',
            'image.image' => 'Файл должен быть изображением.',
            'image.mimes' => 'Изображение должно быть в формате jpeg, png, jpg или gif.',
            'image.max' => 'Размер изображения не должен превышать 2 МБ.',
            'discount_amount.required' => 'Укажите размер скидки.',
            'discount_amount.numeric' => 'Размер скидки должен быть числом.',
            'discount_amount.min' => 'Размер скидки не может быть меньше 0.',
            'discount_type.required' => 'Выберите тип скидки.',
            'discount_type.in' => 'Некорректный тип скидки.',
            'discount_behavior.required' => 'Выберите поведение промокода.',
            'discount_behavior.in' => 'Некорректное поведение промокода.',
            'starts_at.date' => 'Дата начала должна быть корректной датой.',
            'expires_at.required' => 'Укажите дату окончания или включите бессрочный промокод.',
            'expires_at.date' => 'Дата окончания должна быть корректной датой.',
            'expires_at.after_or_equal' => 'Дата окончания должна быть не раньше даты начала.',
            'is_unlimited.boolean' => 'Поле бессрочного промокода должно быть да или нет.',
            'max_uses.integer' => 'Максимальное количество использований должно быть целым числом.',
            'max_uses.min' => 'Максимальное количество использований должно быть не меньше 1.',
            'once_per_client.boolean' => 'Поле «Один раз на пользователя» должно быть да или нет.',
            'min_order_amount.numeric' => 'Минимальная сумма заказа должна быть числом.',
            'min_order_amount.min' => 'Минимальная сумма заказа не может быть отрицательной.',
            'is_active.boolean' => 'Поле активности должно быть да или нет.',
            'customer_type.in' => 'Некорректная аудитория промокода.',
            'client_ids.array' => 'Клиенты должны быть массивом.',
            'client_ids.prohibited' => 'Для гостевого промокода нельзя выбирать конкретных клиентов.',
            'client_ids.*.exists' => 'Выбран несуществующий клиент.',
            'client_id.exists' => 'Выбран несуществующий клиент.',
            'product_ids.array' => 'Товары должны быть массивом.',
            'applies_to_all_products.boolean' => 'Поле применения ко всем товарам должно быть да или нет.',
            'applies_to_all_clients.required' => 'Для гостевого промокода нужно включить доступность для всех клиентов.',
            'applies_to_all_clients.boolean' => 'Поле доступности всем клиентам должно быть да или нет.',
            'applies_to_all_clients.accepted' => 'Гостевой промокод должен быть доступен всем клиентам.',
            'template_type.in' => 'Некорректный тип шаблона.',
            'type.in' => 'Некорректный тип применения промокода.',
        ];
    }

    private function validationAttributes(): array
    {
        return [
            'code' => 'промокод',
            'description' => 'описание',
            'image' => 'изображение',
            'discount_amount' => 'размер скидки',
            'discount_type' => 'тип скидки',
            'discount_behavior' => 'поведение промокода',
            'starts_at' => 'дата начала',
            'expires_at' => 'дата окончания',
            'is_unlimited' => 'бессрочный промокод',
            'max_uses' => 'максимальное количество использований',
            'once_per_client' => 'один раз на пользователя',
            'min_order_amount' => 'минимальная сумма заказа',
            'is_active' => 'активность',
            'customer_type' => 'аудитория',
            'client_ids' => 'клиенты',
            'client_id' => 'клиент',
            'product_ids' => 'товары',
            'applies_to_all_products' => 'применение ко всем товарам',
            'applies_to_all_clients' => 'доступность всем клиентам',
            'template_type' => 'тип шаблона',
            'type' => 'тип применения',
        ];
    }


}
