<?php

use App\Http\Controllers\Api\Admin\CartAnalyticsController;
use App\Http\Controllers\Api\Admin\CartController;
use App\Http\Controllers\Api\Admin\CategoryController;
use App\Http\Controllers\Api\Admin\CDEKController;
use App\Http\Controllers\Api\Admin\ChatsIntegrationController;
use App\Http\Controllers\Api\Admin\ClientContactController;
use App\Http\Controllers\Api\Admin\ClientController;
use App\Http\Controllers\Api\Admin\ColorController;
use App\Http\Controllers\Api\Admin\ContactRequestController;
use App\Http\Controllers\Api\Admin\ThirdPartyIntegrations\AmneziaVpnController;
use App\Http\Controllers\Api\Admin\RestockSubscriptionController as AdminRestockSubscriptionController;
use App\Http\Controllers\Api\Admin\ConversationController;
use App\Http\Controllers\Api\Admin\CountriesController;
use App\Http\Controllers\Api\Admin\DeliveryCountryController;
use App\Http\Controllers\Api\Admin\DeliveryMethodController;
use App\Http\Controllers\Api\Admin\DeliveryRateController;
use App\Http\Controllers\Api\Admin\DeliveryZoneController;
use App\Http\Controllers\Api\Admin\DiscountAnalyticsController;
use App\Http\Controllers\Api\Admin\DiscountController;
use App\Http\Controllers\Api\Admin\Export\ClientExportController;
use App\Http\Controllers\Api\Admin\Import\ClientImportController;
use App\Http\Controllers\Api\Admin\Import\OrderImportController;
use App\Http\Controllers\Api\Admin\Export\OrderExportController;
use App\Http\Controllers\Api\Admin\Export\ReviewExportController;
use App\Http\Controllers\Api\Admin\FavoriteController;
use App\Http\Controllers\Api\Admin\FinancialAnalyticsController;
use App\Http\Controllers\Api\Admin\GiftCard\GiftCardController;
use App\Http\Controllers\Api\Admin\MoySkladController;
use App\Http\Controllers\Api\Admin\NotificationController;
use App\Http\Controllers\Api\Admin\OrderController;
use App\Http\Controllers\Api\Public\Order\PublicCheckoutController;
use App\Http\Controllers\Api\Public\Order\CloudPaymentsController;
use App\Http\Controllers\Api\Public\Order\YandexPayController;
use App\Http\Controllers\Api\Public\Order\RobokassaController;
use App\Http\Controllers\Api\Public\Order\PublicOrderController;
use App\Http\Controllers\Api\Admin\OrderStatsController;
use App\Http\Controllers\Api\Admin\OrderViewController;
use App\Http\Controllers\Api\Admin\OtoBanner\OtoBannerAnalyticsController;
use App\Http\Controllers\Api\Admin\OtoBanner\OtoBannerController;
use App\Http\Controllers\Api\Admin\Product\ProductAttributeController;
use App\Http\Controllers\Api\Admin\ProductController;
use App\Http\Controllers\Api\Admin\ProductImageController;
use App\Http\Controllers\Api\Admin\MediaLibraryController;
use App\Http\Controllers\Api\Admin\ProductOrderController;
use App\Http\Controllers\Api\Admin\ProductVariantController;
use App\Http\Controllers\Api\Admin\PromoCodeClientController;
use App\Http\Controllers\Api\Admin\PromoCodeProductController;
use App\Http\Controllers\Api\Admin\PromoCodeUsageController;
use App\Http\Controllers\Api\Admin\Promotion\PromotionController;
use App\Http\Controllers\Api\Admin\ReviewController;
use App\Http\Controllers\Api\Admin\RoleController;
use App\Http\Controllers\Api\Admin\RedEnvelopeController;
use App\Http\Controllers\Api\Admin\RedEnvelopeIssueController;
use App\Http\Controllers\Api\Admin\RedEnvelopeRaffleController;
use App\Http\Controllers\Api\Admin\Segment\SegmentController;
use App\Http\Controllers\Api\Admin\ShipmentController;
use App\Http\Controllers\Api\Admin\SimpleProductController;
use App\Http\Controllers\Api\Admin\SlideController;
use App\Http\Controllers\Api\Admin\Statuses\StatusController;
use App\Http\Controllers\Api\Admin\Tag\ClientTagController;
use App\Http\Controllers\Api\Admin\Tag\TagController;
use App\Http\Controllers\Api\Admin\TaskController;
use App\Http\Controllers\Api\Admin\TaskLabelController;
use App\Http\Controllers\Api\Admin\TaskPriorityController;
use App\Http\Controllers\Api\Admin\TaskStatusController;
use App\Http\Controllers\Api\Admin\ThirdPartyIntegrations\Max\MaxSettingsController;
use App\Http\Controllers\Api\Admin\ThirdPartyIntegrations\Max\MaxWebhookController;
use App\Http\Controllers\Api\Admin\ThirdPartyIntegrations\Settings\AnalyticsSettingsController;
use App\Http\Controllers\Api\Admin\ThirdPartyIntegrations\Vk\VKWebhookController;
use App\Http\Controllers\Api\Admin\ThirdPartyIntegrations\VKSettingsController;
use App\Http\Controllers\Api\Admin\UnitController;
use App\Http\Controllers\Api\Admin\UserController;
use App\Http\Controllers\Api\Admin\YandexDeliverySettingsController;
use App\Http\Controllers\Api\Admin\Utm\MarketingChannelController;
use App\Http\Controllers\Api\Admin\TrafficSourcesController;
use App\Http\Controllers\Api\Admin\Utm\UtmAnalyticsController;
use App\Http\Controllers\Api\Admin\Utm\UtmLinkController;
use App\Http\Controllers\Api\Admin\Utm\UtmTagController;
use App\Http\Controllers\Api\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Api\Auth\ConfirmablePasswordController;
use App\Http\Controllers\Api\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Api\Auth\EmailVerificationPromptController;
use App\Http\Controllers\Api\Auth\NewPasswordController;
use App\Http\Controllers\Api\Auth\PasswordController;
use App\Http\Controllers\Api\Auth\PasswordResetLinkController;
use App\Http\Controllers\Api\Auth\RegisteredUserController;
use App\Http\Controllers\Api\Auth\VerifyEmailController;
use App\Http\Controllers\Api\DeliveryController;
use App\Http\Controllers\Api\Delivery\CdekDeliveryController;
use App\Http\Controllers\Api\Delivery\PochtaDeliveryController;
use App\Http\Controllers\Api\Delivery\YandexDeliveryController;
use App\Http\Controllers\WebhookController;
use App\Http\Controllers\Api\PromoCodeController;
use App\Http\Controllers\Api\Public\Cart\CartPriceController;
use App\Http\Controllers\Api\Public\Cart\CartRestoreController;
use App\Http\Controllers\Api\Public\Catalog\CatalogController;
use App\Http\Controllers\Api\Public\Catalog\RestockSubscriptionController;
use App\Http\Controllers\Api\Public\Chat\ChatBindingController;
use App\Http\Controllers\Api\Public\Conversation\PublicConversationController;
use App\Http\Controllers\Api\Public\GiftCard\GiftCardPublicController;
use App\Http\Controllers\Api\Public\OtoBanner\PublicOtoBannerController;
use App\Http\Controllers\Api\Public\Promotion\PromotionPublicController;
use App\Http\Controllers\Api\Public\Review\ProductReviewController;
use App\Http\Controllers\Api\Public\WhatsApp\WhatsAppWebhookController;
use App\Http\Controllers\Api\Review\ReviewLikeController;
use App\Http\Controllers\Api\SearchController;
use DefStudio\Telegraph\Controllers\WebhookController as TelegraphWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/telegraph/{token}/webhook', [TelegraphWebhookController::class, 'handle'])
    ->name('api.telegraph.webhook');

Route::post('/webhooks/yookassa', [WebhookController::class, 'yookassa'])
    ->name('api.webhooks.yookassa');
Route::post('/webhooks/cloudpayments/check', [CloudPaymentsController::class, 'check'])
    ->name('api.webhooks.cloudpayments.check');
Route::post('/webhooks/cloudpayments/pay', [CloudPaymentsController::class, 'pay'])
    ->name('api.webhooks.cloudpayments.pay');
Route::post('/webhooks/cloudpayments/fail', [CloudPaymentsController::class, 'fail'])
    ->name('api.webhooks.cloudpayments.fail');
Route::post('/webhooks/cloudpayments/refund', [CloudPaymentsController::class, 'refund'])
    ->name('api.webhooks.cloudpayments.refund');
// Robokassa: Result — серверное уведомление (подпись Пароль #2), Success/Fail —
// редиректы покупателя (метод POST по настройке магазина, GET допускаем).
Route::post('/webhooks/robokassa/result', [RobokassaController::class, 'result'])
    ->name('api.webhooks.robokassa.result');
Route::match(['get', 'post'], '/webhooks/robokassa/success', [RobokassaController::class, 'success'])
    ->name('api.webhooks.robokassa.success');
Route::match(['get', 'post'], '/webhooks/robokassa/fail', [RobokassaController::class, 'fail'])
    ->name('api.webhooks.robokassa.fail');

// auth user
Route::middleware('guest')->group(function () {
    //    Route::post('register', [RegisteredUserController::class, 'register']);
    Route::post('login', [AuthenticatedSessionController::class, 'login']);
    Route::post('check-verification', [AuthenticatedSessionController::class, 'check_verification']);
});

Route::prefix('/public')->group(function () {

    // Длинная UTM-ссылка приходит сначала на витрину с ?utm_link={slug}.
    // Middleware витрины переводит её сюда, чтобы записать визит и поставить
    // utm_link_id до возврата на целевую страницу с UTM-параметрами.
    Route::get('/utm/track/{slug}', [\App\Http\Controllers\Public\UtmRedirectController::class, 'handle'])
        ->where('slug', '[a-z0-9]{8}')
        ->name('public.utm.track');

    Route::get('/settings/analytics', [AnalyticsSettingsController::class, 'getAnalyticsSettings']);

    // Новый визит на сайт: источник перехода для заказа и раздела «Источники посещений».
    Route::post('/visits', [\App\Http\Controllers\Api\Public\TrafficVisitController::class, 'store'])
        ->middleware('throttle:60,1');

    Route::prefix('oto-banners')->name('public.oto-banners.')->group(function () {

        // Получить активный баннер для устройства
        Route::get('/active', [PublicOtoBannerController::class, 'getActive'])
            ->name('active');

        // Трекинг просмотра баннера
        Route::post('/{otoBanner}/view', [PublicOtoBannerController::class, 'trackView'])
            ->name('view');

        // Отправить форму баннера
        Route::post('/{otoBanner}/submit', [PublicOtoBannerController::class, 'submit'])
            ->name('submit');
    });

    Route::prefix('gift-cards')->name('gift-cards.')->group(function () {
        // Валидация кода карты (проверка баланса)
        Route::post('/validate', [GiftCardPublicController::class, 'validate'])
            ->name('validate');

        // Альтернативный endpoint для проверки баланса
        Route::post('/check-balance', [GiftCardPublicController::class, 'checkBalance'])
            ->name('check-balance');
    });

    Route::prefix('promotions')->name('promotions.')->group(function () {
        // Получить список активных акций
        Route::get('/', [PromotionPublicController::class, 'index'])
            ->name('index');

        // Проверить применимые акции для корзины
        Route::post('/check-applicable', [PromotionPublicController::class, 'checkApplicable'])
            ->name('check-applicable');
    });

    // Публичный пересчёт цен товаров в корзине. Используется фронтом перед
    // оформлением заказа, чтобы синхронизировать «старые» цены из localStorage
    // с актуальными ценами/скидками на бэке (см. CartPriceController).
    Route::prefix('cart')->name('cart.')->group(function () {
        Route::post('/refresh-prices', [CartPriceController::class, 'refresh'])
            ->name('refresh-prices');

        // Восстановление брошенной корзины по токену из письма (фича
        // «Брошенная корзина»). Публичный, без авторизации, с rate-limit.
        // Новый канонический путь /cart/recovery/{token} (универсальная корзина),
        // старый /cart/restore/{token} оставлен алиасом. См. docs/tasks/universal-cart.md.
        Route::middleware('throttle:30,1')
            ->get('/recovery/{token}', [CartRestoreController::class, 'show'])
            ->name('recovery');

        Route::middleware('throttle:30,1')
            ->get('/restore/{token}', [CartRestoreController::class, 'show'])
            ->name('restore');
    });

    // SEO витрины: тексты страниц и данные для sitemap.xml (docs/tasks/seo-basics.md)
    Route::get('/seo/page', [\App\Http\Controllers\Api\Public\SeoController::class, 'page']);
    Route::get('/seo/sitemap', [\App\Http\Controllers\Api\Public\SeoController::class, 'sitemap']);

    Route::prefix('catalog')->name('catalog.')->group(function () {

        // Категории для меню каталога
        Route::get('/menu-categories', [CatalogController::class, 'menuCategories'])
            ->name('menu-categories');

        // Баннеры для главной страницы
        Route::get('/home-banners', [CatalogController::class, 'homeBanners'])
            ->name('home-banners');

        // Товары каталога с фильтрами
        Route::get('/products', [CatalogController::class, 'products'])
            ->name('products');

        Route::get('/products/{product}/reviews', ProductReviewController::class)
            ->whereNumber('product')
            ->name('products.reviews');

        Route::get('/products/{slug}', [CatalogController::class, 'getProduct'])
            ->name('products');
    });

    // Подписка «Сообщить о поступлении» (публичная, без авторизации).
    // Throttle: 10 запросов в минуту с одного IP — анти-спам.
    Route::middleware('throttle:10,1')
        ->post('/restock-subscriptions', [RestockSubscriptionController::class, 'store'])
        ->name('public.restock-subscriptions.store');

    Route::prefix('statuses')->name('statuses.')->group(function () {
        Route::get('/', [StatusController::class, 'index'])->name('index');
    });

    Route::post('/vk/webhook', [VKWebhookController::class, 'webhook']);
    Route::post('/whatsapp/webhook', [WhatsAppWebhookController::class, 'webhook']);
    Route::post('/max/webhook', [MaxWebhookController::class, 'webhook']);
    // CDEK has no documented callback signature. A notification only queues a
    // subsequent authoritative API read, while this limit prevents queue abuse.
    Route::middleware('throttle:60,1')->post('/webhooks/cdek', [CdekDeliveryController::class, 'webhook']);

    Route::prefix('/conversations')->group(function () {
        Route::get('/client', [PublicConversationController::class, 'getOrCreateForClient']);
        Route::post('/{conversation}/reply', [PublicConversationController::class, 'reply']);
        Route::post('/{conversation}/read', [PublicConversationController::class, 'read']);
    });

    // Deeplink-ссылки мессенджеров с токеном привязки для виджета чата витрины.
    // См. docs/tasks/messenger-deeplink-binding.md
    Route::get('/chat/messenger-links', [ChatBindingController::class, 'messengerLinks']);

    Route::prefix('delivery')->name('delivery.')->group(function () {

        Route::post('/calculate', [DeliveryController::class, 'calculate'])->name('calculate');

        Route::post('/available-methods', [DeliveryController::class, 'getAvailableMethods'])
            ->name('available-methods');

        Route::get('/track/{tracking_number}', [DeliveryController::class, 'track'])
            ->name('track');

        // Публичный список способов доставки для витрины (нужен в т.ч. гостям
        // на /checkout). Возвращает только активные, без чувствительных полей —
        // тот же контроллер, что используется в админке.
        Route::get('/methods', [DeliveryMethodController::class, 'get_all_delivery_methods'])
            ->name('methods');

        // Яндекс.Доставка (Platform API / доставка по России)
        Route::prefix('yandex')->name('yandex.')->group(function () {
            Route::get('/tariffs', [YandexDeliveryController::class, 'tariffs'])->name('tariffs');
            Route::get('/location', [YandexDeliveryController::class, 'detectLocation'])->name('location');
            Route::get('/geocode', [YandexDeliveryController::class, 'geocode'])->middleware('throttle:60,1')->name('geocode');
            Route::get('/pvz', [YandexDeliveryController::class, 'pvz'])->name('pvz');
            Route::post('/calculate', [YandexDeliveryController::class, 'calculate'])->name('calculate');
            Route::post('/offers/confirm', [YandexDeliveryController::class, 'confirmOffer'])->name('offers.confirm');
            Route::get('/request/{requestId}', [YandexDeliveryController::class, 'requestInfo'])->name('request.info');
        });

        Route::prefix('cdek')->name('cdek.')->group(function () {
            Route::get('/cities', [CdekDeliveryController::class, 'cities']);
            Route::get('/pvz', [CdekDeliveryController::class, 'pickupPoints']);
            Route::post('/calculate', [CdekDeliveryController::class, 'calculate']);
        });

        // Почта России (API «Отправка»): поиск отделений и расчёт для чекаута.
        Route::prefix('pochta')->name('pochta.')->group(function () {
            Route::get('/offices', [PochtaDeliveryController::class, 'offices'])->middleware('throttle:60,1')->name('offices');
            Route::get('/postamats', [PochtaDeliveryController::class, 'postamats'])->middleware('throttle:60,1')->name('postamats');
            Route::post('/calculate', [PochtaDeliveryController::class, 'calculate'])->middleware('throttle:60,1')->name('calculate');
        });

        // Бесплатная доставка: оценка правил для показанных покупателю
        // вариантов доставки + подсказка «до бесплатной осталось N ₽».
        // Только чтение; итоговая цена доставки считается при создании заказа.
        // См. docs/tasks/free-shipping.md
        Route::middleware('throttle:60,1')->post(
            '/free-shipping/evaluate',
            [\App\Http\Controllers\Api\Public\Delivery\FreeShippingController::class, 'evaluate']
        )->name('free-shipping.evaluate');

    });

    // Публичный просмотр заказа по view_token (используется на витрине /orders/{token})
    Route::get('/orders/{viewToken}', [PublicOrderController::class, 'show'])
        ->where('viewToken', '[a-f0-9]{32}')
        ->name('public.orders.show');

    Route::middleware('throttle:30,1')
        ->post('/orders/{viewToken}/activity', [PublicOrderController::class, 'recordActivity'])
        ->where('viewToken', '[a-f0-9]{32}')
        ->name('public.orders.activity');

    // Публичный чекаут — оформление заказа без обязательной авторизации.
    // Если в заголовке Authorization приходит валидный Bearer-токен sanctum,
    // заказ привяжется к клиенту; иначе оформится как гостевой (client_id = NULL).
    // Throttle: 30 запросов в минуту с одного IP — защита от ботов/спама.
    Route::middleware('throttle:30,1')
        ->post('/orders', [PublicCheckoutController::class, 'store'])
        ->name('public.orders.store');

    // Отписка от рекламных писем по подписанной ссылке из подвала письма.
    Route::middleware(['signed', 'throttle:30,1'])->group(function () {
        Route::get('/email/unsubscribe', [\App\Http\Controllers\Api\Public\EmailUnsubscribeController::class, 'show'])
            ->name('email.unsubscribe');
        Route::post('/email/unsubscribe', [\App\Http\Controllers\Api\Public\EmailUnsubscribeController::class, 'confirm'])
            ->name('email.unsubscribe.confirm');
    });

    Route::middleware('throttle:10,1')
        ->post('/orders/{viewToken}/cloudpayments/intent', [CloudPaymentsController::class, 'intent'])
        ->where('viewToken', '[a-f0-9]{32}')
        ->name('public.orders.cloudpayments.intent');
    // Какие дополнительные способы оплаты показать в чекауте (Bearer необязателен).
    Route::middleware('throttle:60,1')
        ->get('/checkout/payment-options', [RobokassaController::class, 'checkoutOptions'])
        ->name('public.checkout.payment-options');
    // Сверка оплаты с Robokassa после возврата из окна оплаты (Result URL может задержаться).
    Route::middleware('throttle:30,1')
        ->post('/orders/{viewToken}/robokassa/status', [RobokassaController::class, 'status'])
        ->where('viewToken', '[a-f0-9]{32}')
        ->name('public.orders.robokassa.status');
    Route::middleware('throttle:10,1')
        ->post('/orders/{viewToken}/robokassa/intent', [RobokassaController::class, 'intent'])
        ->where('viewToken', '[a-f0-9]{32}')
        ->name('public.orders.robokassa.intent');
    Route::middleware('throttle:10,1')
        ->post('/orders/{viewToken}/yandex-pay/intent', [YandexPayController::class, 'intent'])
        ->where('viewToken', '[a-f0-9]{32}')
        ->name('public.orders.yandex-pay.intent');
    // Сверка статуса после возврата с формы Яндекс Пэй: redirect браузера
    // оплату не подтверждает, а уведомление может задержаться.
    Route::middleware('throttle:30,1')
        ->post('/orders/{viewToken}/yandex-pay/status', [YandexPayController::class, 'status'])
        ->where('viewToken', '[a-f0-9]{32}')
        ->name('public.orders.yandex-pay.status');

});

// client - admin
Route::get('/products', [ProductController::class, 'index']);

Route::get('/admin-user', [AuthenticatedSessionController::class, 'get_admin_user'])
    ->middleware(['auth:sanctum', 'staff']);

Route::prefix('/countries')->group(function () {
    Route::get('/', [CountriesController::class, 'countries']);
    Route::get('/regions', [CountriesController::class, 'regions']);
    Route::get('/cities', [CountriesController::class, 'cities']);
});

Route::get('/regions/search', [CountriesController::class, 'searchRegions']);
Route::get('/cities/search', [CountriesController::class, 'searchCities']);

// Route::get('products/{product}/images-path', [ProductImageController::class, 'index']);
Route::get('/products/{product}/image', [ProductImageController::class, 'getProductImage']);
Route::get('/product/image/{name}', [ProductImageController::class, 'getProductImageByName']);
Route::get('/products/{product}/main-image', [ProductImageController::class, 'getMainProductImage']);

// contact-requests_public
Route::post('/contact-requests', [ContactRequestController::class, 'store']);

// forImages
Route::get('get_slides', [SlideController::class, 'getSlidesForFrontend']);
Route::get('slides/getImage', [SlideController::class, 'getSlideImage']);
Route::get('/users/get-profile/image', [UserController::class, 'getProfileImage']);

// getImagePromoCode
Route::get('promo-code/getImage', [PromoCodeController::class, 'getImage']);

// Проверка промокода в корзине: гость и авторизованный клиент; токен читается внутри (sanctum),
// лимит запросов защищает от перебора кодов.
Route::get('/promo-codes/validate', [PromoCodeController::class, 'validate'])->middleware('throttle:30,1');

// clients
Route::prefix('/cart-items')->group(function () {
    Route::get('/', [CartController::class, 'cart_items']);
    Route::post('/add-to-cart', [CartController::class, 'add_item_to_cart']);
    Route::post('/add-multiple-items-to-cart', [CartController::class, 'add_multiple_items_to_cart']);
    Route::delete('/cancel', [CartController::class, 'cancel_cart']);
    Route::delete('/remove-item', [CartController::class, 'remove_single_item_from_cart']);
});

// Универсальная серверная корзина (гость + клиент) — единые эндпоинты на
// CartResolver. Работают идентично для гостя (cookie guest_token) и клиента
// (Sanctum-токен). Старые /cart-items/* оставлены как алиасы на переходный
// период. См. docs/tasks/universal-cart.md.
Route::prefix('/cart')->group(function () {
    Route::get('/', [CartController::class, 'cart_items']);
    Route::delete('/', [CartController::class, 'clear_cart']);
    Route::post('/items', [CartController::class, 'add_item_to_cart']);
    Route::post('/items/bulk', [CartController::class, 'add_multiple_items_to_cart']);
    Route::patch('/items', [CartController::class, 'add_item_to_cart']);
    Route::delete('/items', [CartController::class, 'remove_single_item_from_cart']);
    Route::patch('/contact', [CartController::class, 'update_contact']);
    Route::delete('/cancel', [CartController::class, 'cancel_cart']);
});

// colors
Route::get('/colors', [ColorController::class, 'index']);
Route::get('/colors/used-in-catalog', [ColorController::class, 'get_colors']);

Route::get('reviews/product/{product}', [ReviewController::class, 'productReviews']);

Route::get('search', [SearchController::class, 'search'])->name('api.search');

Route::prefix('reviews')->group(function () {
    Route::get('/', [ReviewController::class, 'index']);
    Route::get('/home-random', [ReviewController::class, 'getMainPageReviews']);
    Route::get('/attributes', [ReviewController::class, 'attributes']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/', [ReviewController::class, 'store']);
        Route::post('{review}/publish', [ReviewController::class, 'publish']);
        Route::post('{review}/unpublish', [ReviewController::class, 'unpublish']);
        Route::post('{review}/respond', [ReviewController::class, 'respond']);
        Route::delete('{review}', [ReviewController::class, 'destroy']);

        Route::post('{review}/like', [ReviewLikeController::class, 'like']);
        Route::delete('{review}/unlike', [ReviewLikeController::class, 'unlike']);

    });

});

Route::middleware('auth:sanctum')->prefix('favorites')->group(function () {
    Route::post('/sync', [FavoriteController::class, 'sync']);
    Route::post('/add', [FavoriteController::class, 'toggle']);
    Route::get('/', [FavoriteController::class, 'favorites']);
});

// admin panel api dashboard
Route::post('/admin-login', [AuthenticatedSessionController::class, 'admin_login']);
Route::get('/client-user', [AuthenticatedSessionController::class, 'get_user'])
    ->middleware('auth:sanctum');

Route::post('forgot-password', [PasswordResetLinkController::class, 'store']);
Route::post('reset-password', [NewPasswordController::class, 'store']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('verify-email', EmailVerificationPromptController::class);
    Route::get('verify-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1']);
    Route::post('email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:6,1');
    Route::post('confirm-password', [ConfirmablePasswordController::class, 'store']);
    Route::put('password', [PasswordController::class, 'update']);
    Route::post('logout', [AuthenticatedSessionController::class, 'destroy']);
});

// Админка: только сотрудники. Маршруты личного кабинета покупателя внутри группы
// помечены ->withoutMiddleware('staff'); полный список — в StaffOnlyApiTest.
Route::middleware(['auth:sanctum', 'staff'])->group(function () {

    // Экспорт данных
    Route::prefix('import')->name('import.')->group(function () {
        Route::post('/clients', [ClientImportController::class, 'import'])
            ->name('clients');
        Route::post('/orders', [OrderImportController::class, 'import'])
            ->name('orders');
    });

    Route::prefix('export')->name('export.')->group(function () {

        Route::post('/clients', [ClientExportController::class, 'export'])
            ->name('clients');

        Route::post('/reviews', [ReviewExportController::class, 'export'])
            ->name('reviews');

        Route::post('/orders', [OrderExportController::class, 'export'])
            ->name('orders');

    });

    Route::prefix('oto-banners')->name('oto-banners.')->group(function () {

        // CRUD баннеров
        Route::get('/', [OtoBannerController::class, 'index'])
            ->name('index');

        Route::post('/', [OtoBannerController::class, 'store'])
            ->name('store');

        Route::get('/{otoBanner}', [OtoBannerController::class, 'show'])
            ->name('show');

        Route::put('/{otoBanner}', [OtoBannerController::class, 'update'])
            ->name('update');

        Route::delete('/{otoBanner}', [OtoBannerController::class, 'destroy'])
            ->name('destroy');

        // Дополнительные действия с баннером
        Route::post('/{otoBanner}/duplicate', [OtoBannerController::class, 'duplicate'])
            ->name('duplicate');

        Route::post('/{otoBanner}/toggle-status', [OtoBannerController::class, 'toggleStatus'])
            ->name('toggle-status');

        // Заявки по баннеру
        Route::get('/{otoBanner}/submissions', [OtoBannerController::class, 'submissions'])
            ->name('submissions');

        // Все OTO заявки (из всех баннеров)
        Route::get('/submissions/all', [OtoBannerController::class, 'allSubmissions'])
            ->name('submissions.all');

        // Прикрепить менеджера к заявке
        Route::post('/submissions/{submissionId}/attach-manager', [OtoBannerController::class, 'attachManager'])
            ->name('submissions.attach-manager');

        // ============================================
        // АНАЛИТИКА
        // ============================================

        // Сводная аналитика по всем баннерам
        Route::get('/analytics/summary', [OtoBannerAnalyticsController::class, 'summary'])
            ->name('analytics.summary');

        // Аналитика конкретного баннера
        Route::get('/{otoBanner}/analytics', [OtoBannerAnalyticsController::class, 'show'])
            ->name('analytics.show');

        // График по баннеру
        Route::get('/{otoBanner}/analytics/chart', [OtoBannerAnalyticsController::class, 'chart'])
            ->name('analytics.chart');

        // Экспорт аналитики
        Route::get('/{otoBanner}/analytics/export', [OtoBannerAnalyticsController::class, 'export'])
            ->name('analytics.export');
    });

    Route::prefix('gift-cards')->name('gift-cards.')->group(function () {
        Route::get('/', [GiftCardController::class, 'index'])
            ->name('index');

        // Статистика
        Route::get('/statistics', [GiftCardController::class, 'statistics'])
            ->name('statistics');

        // Экспорт в CSV
        Route::get('/export', [GiftCardController::class, 'export'])
            ->name('export');

        // Детали конкретной карты
        Route::get('/{giftCard}', [GiftCardController::class, 'show'])
            ->name('show');

        // Аннулировать карту
        Route::post('/{giftCard}/cancel', [GiftCardController::class, 'cancel'])
            ->name('cancel');

        // Переотправить карту
        Route::post('/{giftCard}/resend', [GiftCardController::class, 'resend'])
            ->name('resend');
    });

    Route::prefix('tags')->group(function () {
        // CRUD для тегов
        Route::get('/', [TagController::class, 'index']);           // Список всех тегов
        Route::post('/', [TagController::class, 'store']);          // Создать тег
        Route::get('/{tag}', [TagController::class, 'show']);       // Получить тег
        Route::put('/{tag}', [TagController::class, 'update']);     // Обновить тег
        Route::delete('/{tag}', [TagController::class, 'destroy']); // Удалить тег

        // Статистика
        Route::get('/statistics/usage', [TagController::class, 'statistics']);
    });

    Route::prefix('clients/{client}/tags')->group(function () {
        // Получить все теги клиента
        Route::get('/', [ClientTagController::class, 'index']);

        // Заменить все теги клиента
        Route::post('/sync', [ClientTagController::class, 'sync']);

        // Добавить один тег к клиенту
        Route::post('/attach', [ClientTagController::class, 'attach']);

        // Удалить тег у клиента
        Route::post('/detach', [ClientTagController::class, 'detach']);
    });

    Route::prefix('segments')->name('segments.')->group(function () {

        // Список сегментов
        Route::get('/', [SegmentController::class, 'index'])->name('index');

        // Создать сегмент
        Route::post('/', [SegmentController::class, 'store'])->name('store');

        // Синхронизировать все сегменты с актуальными заказами/клиентами
        Route::post('/recalculate-all', [SegmentController::class, 'recalculateAll'])->name('recalculate-all');

        // Получить сегмент
        Route::get('/{segment}', [SegmentController::class, 'show'])->name('show');

        // Обновить сегмент
        Route::put('/{segment}', [SegmentController::class, 'update'])->name('update');

        // Удалить сегмент
        Route::delete('/{segment}', [SegmentController::class, 'destroy'])->name('destroy');

        // Переключить активность
        Route::post('/{segment}/toggle-active', [SegmentController::class, 'toggleActive'])->name('toggle-active');

        // Пересчитать клиентов вручную
        Route::post('/{segment}/recalculate', [SegmentController::class, 'recalculate'])->name('recalculate');

        //  Доступные клиенты для добавления (которых НЕТ в сегменте)
        Route::get('/{segment}/available-clients', [SegmentController::class, 'getAvailableClients'])->name('available-clients');

        // Клиенты сегмента
        Route::get('/{segment}/clients', [SegmentController::class, 'getClients'])->name('clients');

        // Добавить клиентов в сегмент
        Route::post('/{segment}/clients', [SegmentController::class, 'attachClients'])->name('attach-clients');

        // Удалить клиентов из сегмента
        Route::delete('/{segment}/clients', [SegmentController::class, 'detachClients'])->name('detach-clients');

        Route::put('/{segment}/promotions', [SegmentController::class, 'syncPromotions'])->name('sync-promotions');

        // Прикрепить промокоды к сегменту
        Route::post('/{segment}/promo-codes', [SegmentController::class, 'attachPromoCodes'])->name('attach-promo-codes');

        // Открепить промокоды от сегмента
        Route::delete('/{segment}/promo-codes', [SegmentController::class, 'detachPromoCodes'])->name('detach-promo-codes');

        // Статистика сегмента
        Route::get('/{segment}/statistics', [SegmentController::class, 'statistics'])->name('statistics');

        // Предпросмотр экспорта
        Route::get('/{segment}/export-preview', [SegmentController::class, 'exportPreview'])->name('export-preview');

        // Экспорт в CSV
        Route::get('/{segment}/export', [SegmentController::class, 'export'])->name('export');
    });

    // notification
    Route::get('/notifications/counter', [NotificationController::class, 'counter']);

    // updateUserProfile
    Route::put('users/update-profile/{user}', [UserController::class, 'update_profile']);
    Route::post('/users/update-profile/image', [UserController::class, 'update_profile_image']);

    // Акция «Красный конверт»: конверты, подарки и журнал выдач (только для сотрудников, проверка в контроллере).
    Route::prefix('red-envelopes')->name('red-envelopes.')->group(function () {
        Route::get('/', [RedEnvelopeController::class, 'index'])->name('index');
        Route::post('/', [RedEnvelopeController::class, 'store'])->name('store');
        Route::post('/email-images', [RedEnvelopeController::class, 'uploadEmailImage'])->name('email-images');
        Route::post('/preview-letter', [RedEnvelopeController::class, 'previewLetter'])->name('preview-letter');
        Route::get('/{redEnvelope}', [RedEnvelopeController::class, 'show'])->name('show');
        Route::put('/{redEnvelope}', [RedEnvelopeController::class, 'update'])->name('update');
        Route::delete('/{redEnvelope}', [RedEnvelopeController::class, 'destroy'])->name('destroy');
        Route::post('/{redEnvelope}/toggle-active', [RedEnvelopeController::class, 'toggleActive'])->name('toggle-active');
        Route::get('/{redEnvelope}/issues', [RedEnvelopeController::class, 'issues'])->name('issues');
        Route::get('/{redEnvelope}/participants', [RedEnvelopeRaffleController::class, 'participants'])->name('participants');
        Route::post('/{redEnvelope}/draw', [RedEnvelopeRaffleController::class, 'draw'])->name('draw');
        Route::get('/{redEnvelope}/draws', [RedEnvelopeRaffleController::class, 'history'])->name('draws');
    });

    // Решения менеджера по сертификату и участие заказа в акции (карточка заказа).
    Route::prefix('red-envelope-issues')->name('red-envelope-issues.')->group(function () {
        Route::get('/by-order/{order}', [RedEnvelopeIssueController::class, 'forOrder'])->name('by-order');
        Route::post('/{issue}/revoke', [RedEnvelopeIssueController::class, 'revoke'])->name('revoke');
        Route::post('/{issue}/keep', [RedEnvelopeIssueController::class, 'keep'])->name('keep');
    });

    Route::prefix('/contact-requests')->group(function () {
        Route::get('/', [ContactRequestController::class, 'index']);
        Route::get('/count', [ContactRequestController::class, 'count']);
        Route::get('/{contact_request}', [ContactRequestController::class, 'show']);
        Route::patch('/{contact_request}', [ContactRequestController::class, 'update']);
        Route::delete('/{contact_request}', [ContactRequestController::class, 'destroy']);

        Route::post('{contact_request}/attach-manager', [ContactRequestController::class, 'attachManager'])
            ->name('contact_request.attach-manager');
    });

    // Заявки «Сообщить о поступлении» (Скоро в продаже)
    Route::prefix('/restock-subscriptions')->group(function () {
        Route::get('/', [AdminRestockSubscriptionController::class, 'index']);
        Route::get('/count', [AdminRestockSubscriptionController::class, 'count']);
        Route::get('/{restock_subscription}', [AdminRestockSubscriptionController::class, 'show']);
        Route::put('/{restock_subscription}', [AdminRestockSubscriptionController::class, 'update']);
        Route::delete('/{restock_subscription}', [AdminRestockSubscriptionController::class, 'destroy']);
    });

    Route::prefix('/slides')->group(function () {
        // список слайдов (публично или под auth — см. примечание)
        Route::get('/', [SlideController::class, 'index']);

        // создать слайд (multipart: файл + поля)
        Route::post('/', [SlideController::class, 'store']);

        // получить один слайд
        Route::get('/{slide}', [SlideController::class, 'show']);

        // обновить слайд (PATCH — частичное, PUT — полное)
        Route::patch('/{slide}', [SlideController::class, 'update']);
        Route::put('/{slide}', [SlideController::class, 'update']);

        // переставить на другое место в порядке показа
        Route::post('/{slide}/order', [SlideController::class, 'updateOrder']);

        // удалить
        Route::delete('/{slide}', [SlideController::class, 'destroy']);
    });


    Route::prefix('/delivery-services')->group(function () {

        Route::prefix('/cdek')->group(function () {
            Route::get('/locations', [CDEKController::class, 'get_cdek_locations']);
            Route::get('/locations-cities', [CDEKController::class, 'get_cdek_cities']);
            Route::get('/locations-regions', [CDEKController::class, 'get_cdek_regions']);
            Route::get('/tariffs', [CDEKController::class, 'get_tariffs']);
        });
    });

    Route::prefix('/conversations')->group(function () {

        // for admin_panel
        // Создать новый чат + первое сообщение
        Route::post('/', [ConversationController::class, 'store']);

        // Получить список всех разговоров (чатов)
        Route::get('/', [ConversationController::class, 'index']);

        // Получить все диалоги клиента (для inline-чата на карточке заказа).
        // Ищет по client_id и пытается подобрать «анонимные» диалоги по
        // email / телефону (если внешний ID источника содержит контакты).
        Route::get('/by-client/{client}', [ConversationController::class, 'byClient']);

        // Получить все диалоги заказа, включая гостевые заказы без client_id.
        Route::get('/by-order/{order}', [ConversationController::class, 'byOrder']);

        // Получить подробную информацию о конкретном разговоре по его ID, включая сообщения и участников
        Route::get('/{conversation}', [ConversationController::class, 'show']);

        Route::post('/{conversation}/read', [ConversationController::class, 'markAsRead']);
        Route::post('/{conversation}/unread', [ConversationController::class, 'markAsUnread']);

        // Подобрать клиента для неизвестного чата: варианты и поиск по базе (?search=).
        Route::get('/{conversation}/client-candidates', [ClientContactController::class, 'candidates']);

        // Привязать сохранённого клиента к анонимному диалогу.
        Route::post('/{conversation}/client', [ConversationController::class, 'attachClient']);

        // Создать клиента из анонимного диалога и сразу привязать его.
        Route::post('/{conversation}/client/create', [ConversationController::class, 'createAndAttachClient']);

        // Отправить новое сообщение (ответ) в конкретный разговор
        Route::post('/{conversation}/reply', [ConversationController::class, 'reply']);

        // Закрыть разговор (пометить его как завершённый)
        Route::post('/{conversation}/close', [ConversationController::class, 'close']);

        // Назначить ответственного пользователя (оператора) на разговор
        Route::post('/{conversation}/assign', [ConversationController::class, 'assign']);
    });

    Route::group(['prefix' => 'promo-codes'], function () {
        Route::get('/', [PromoCodeController::class, 'index']);
        Route::post('/', [PromoCodeController::class, 'store']);
        Route::post('/hide', [PromoCodeController::class, 'hide']);
        Route::post('/show', [PromoCodeController::class, 'show']);
        Route::post('/{promoCode}/duplicate', [PromoCodeController::class, 'duplicate']);
        Route::put('/{promoCode}', [PromoCodeController::class, 'update']);
        Route::delete('/{promoCode}', [PromoCodeController::class, 'destroy']);
    });

    Route::group(['prefix' => 'promo-code-clients'], function () {

        Route::get('/available-promo-codes', [PromoCodeClientController::class, 'getAvailablePromoCodes'])->withoutMiddleware('staff');

        Route::get('', [PromoCodeClientController::class, 'index']);
        // Создать новую связь
        Route::post('', [PromoCodeClientController::class, 'store']);
        // Показать конкретную связь
        Route::get('/{promoCodeClient}', [PromoCodeClientController::class, 'show']);
        // Удалить связь
        Route::delete('/{promoCodeClient}', [PromoCodeClientController::class, 'destroy']);

    });

    Route::group(['prefix' => 'promo-code-products'], function () {
        Route::get('', [PromoCodeProductController::class, 'index']);
        Route::get('/products/{promoCodeId}', [PromoCodeProductController::class, 'getProductsByPromoCode']);
        Route::post('', [PromoCodeProductController::class, 'store']);
        Route::get('/{promoCodeProduct}', [PromoCodeProductController::class, 'show']);
        Route::put('/{promoCodeProduct}', [PromoCodeProductController::class, 'update']);
        Route::delete('/{promoCodeProduct}', [PromoCodeProductController::class, 'destroy']);
    });

    Route::prefix('promo-code-usage')->group(function () {

        // Общий список всех использований
        Route::get('/', [PromoCodeUsageController::class, 'index']);

        // Сводная статистика по всем промокодам
        Route::get('/summary', [PromoCodeUsageController::class, 'getSummaryStatistics']);

        // Статистика по конкретному промокоду
        Route::get('/promo-code/{promoCodeId}/statistics', [PromoCodeUsageController::class, 'getPromoCodeStatistics']);

        // Детальная информация по использованию промокода
        Route::get('/promo-code/{promoCodeId}/details', [PromoCodeUsageController::class, 'getPromoCodeUsageDetails']);

        // Топ клиентов по использованию промокода
        Route::get('/promo-code/{promoCodeId}/top-clients', [PromoCodeUsageController::class, 'getTopClients']);

        // Статистика по периодам
        Route::get('/promo-code/{promoCodeId}/by-period', [PromoCodeUsageController::class, 'getUsageByPeriod']);

        // Экспорт статистики в CSV
        Route::get('/promo-code/{promoCodeId}/export', [PromoCodeUsageController::class, 'exportStatistics']);
    });

    // Promotions (Акции)
    Route::prefix('promotions')->name('promotions.')->group(function () {
        // Список акций
        Route::get('/', [PromotionController::class, 'index'])->name('index');

        // Создать акцию
        Route::post('/', [PromotionController::class, 'store'])->name('store');

        // Показать акцию
        Route::get('/{promotion}', [PromotionController::class, 'show'])->name('show');

        // Обновить акцию
        Route::put('/{promotion}', [PromotionController::class, 'update'])->name('update');

        // Удалить акцию
        Route::delete('/{promotion}', [PromotionController::class, 'destroy'])->name('destroy');

        // Создать копию акции
        Route::post('/{promotion}/duplicate', [PromotionController::class, 'duplicate'])->name('duplicate');

        // Получить список товаров для выбора
        Route::get('/products/list', [PromotionController::class, 'getProducts'])->name('products.list');

        // Статистика по акции
        Route::get('/{promotion}/stats', [PromotionController::class, 'stats'])->name('stats');

        // Активировать/деактивировать акцию
        Route::post('/{promotion}/toggle-active', [PromotionController::class, 'toggleActive'])->name('toggle-active');
    });

    Route::prefix('/carts')->group(function () {
        Route::get('/', [CartController::class, 'carts']);
        Route::get('/analytics', [CartAnalyticsController::class, 'cartAnalytics']);
        Route::get('/settings', [\App\Http\Controllers\Api\Admin\CartRecoveryController::class, 'settings']);
        Route::put('/settings', [\App\Http\Controllers\Api\Admin\CartRecoveryController::class, 'update']);
        Route::post('/preview', [\App\Http\Controllers\Api\Admin\CartRecoveryController::class, 'preview']);
        Route::get('/products', [CartController::class, 'products']);
        Route::post('/{cart}/recovery-link', [CartController::class, 'recoveryLink'])->whereNumber('cart');
        Route::get('/{cart}/order-draft', [CartController::class, 'orderDraft'])->whereNumber('cart');
        Route::get('/{cart}', [CartController::class, 'show'])->whereNumber('cart');
        // Ручная отправка напоминания (шаг F). См. docs/tasks/abandoned-cart.md.
        Route::post('/{cart}/remind', [CartController::class, 'remind']);
    });

    // UTM-метки: каналы маркетинга, теги, метки (см. docs/tasks/utm-tracking.md)
    Route::prefix('/utm')->name('utm.')->group(function () {
        // Каналы маркетинга
        Route::get('/marketing-channels', [MarketingChannelController::class, 'index']);
        Route::post('/marketing-channels', [MarketingChannelController::class, 'store']);
        Route::get('/marketing-channels/{marketingChannel}', [MarketingChannelController::class, 'show']);
        Route::put('/marketing-channels/{marketingChannel}', [MarketingChannelController::class, 'update']);
        Route::delete('/marketing-channels/{marketingChannel}', [MarketingChannelController::class, 'destroy']);

        // Теги
        Route::get('/tags', [UtmTagController::class, 'index']);
        Route::post('/tags', [UtmTagController::class, 'store']);
        Route::get('/tags/{utmTag}', [UtmTagController::class, 'show']);
        Route::put('/tags/{utmTag}', [UtmTagController::class, 'update']);
        Route::delete('/tags/{utmTag}', [UtmTagController::class, 'destroy']);

        // UTM-метки
        Route::get('/links', [UtmLinkController::class, 'index']);
        Route::post('/links', [UtmLinkController::class, 'store']);
        Route::get('/links/{utmLink}', [UtmLinkController::class, 'show']);
        Route::put('/links/{utmLink}', [UtmLinkController::class, 'update']);
        Route::delete('/links/{utmLink}', [UtmLinkController::class, 'destroy']);
    });

    // Financial info api
    Route::prefix('/analytics')->group(function () {
        Route::get('/financial-summary-sales', [FinancialAnalyticsController::class, 'financialSummarySales']);
        Route::get('/financial-summary-orders', [FinancialAnalyticsController::class, 'financialSummaryOrders']);
        Route::get('/combined/analytics', [FinancialAnalyticsController::class, 'combined_analytics']);
        Route::get('/discounts/analytics', [DiscountAnalyticsController::class, 'index']);
        Route::get('/report/dashboard', [FinancialAnalyticsController::class, 'report_dashboard']);
        Route::get('/products/income', [FinancialAnalyticsController::class, 'income_by_products']);
        Route::get('/chart', [FinancialAnalyticsController::class, 'weeklyAmount']);
        // UTM-аналитика: сводная таблица + pie + chart
        Route::get('/utm', [UtmAnalyticsController::class, 'index']);
        // «Источники посещений»: визиты, заказы и оплаты по каналам
        Route::get('/traffic-sources', [TrafficSourcesController::class, 'index']);
        Route::get('/traffic-sources/details', [TrafficSourcesController::class, 'details']);
    });

    // Categories
    Route::group(['prefix' => 'categories', 'as' => 'categories.'], function () {
        Route::get('/', [CategoryController::class, 'index']);
        Route::get('/order-options', [CategoryController::class, 'orderOptions']);
        Route::get('/products', [CategoryController::class, 'get_products_of_category']);
        Route::post('/', [CategoryController::class, 'store']);
        Route::post('/reorder', [CategoryController::class, 'reorder']);
        Route::put('/{category}', [CategoryController::class, 'update']);
        Route::delete('/{category}', [CategoryController::class, 'destroy']);
    });

    // Units
    Route::group(['prefix' => 'units', 'as' => 'units.'], function () {
        Route::get('/', [UnitController::class, 'index']);
    });

    //        // Products
    Route::group(['prefix' => 'products', 'as' => 'products.'], function () {

        Route::get('/media-library', [MediaLibraryController::class, 'index']);
        Route::post('/media-library', [MediaLibraryController::class, 'upload']);

        //        Route::get('/', [ProductController::class, 'index']);

        Route::post('/bulk-activate', [ProductController::class, 'bulkActivate']);
        Route::post('/bulk-deactivate', [ProductController::class, 'bulkDeactivate']);

        Route::get('/simple', [SimpleProductController::class, 'index']);

        Route::post('/', [ProductController::class, 'store']);

        Route::get('/{product}/media-library', [MediaLibraryController::class, 'productIndex']);

        Route::get('/{product}', [ProductController::class, 'show']);
        Route::post('/update/{product}', [ProductController::class, 'update']);

        // enhances-dev branch
        Route::get('/price/history', [ProductController::class, 'price_history']);
        Route::get('/{product}/warehouse/history', [ProductController::class, 'warehouse_history']);

        //
        Route::delete('/{product}', [ProductController::class, 'destroy']);
        Route::put('/restore/product', [ProductController::class, 'restoreProduct']);
        Route::post('/{product}/components', [ProductController::class, 'addComponent']);
        Route::delete('/{product}/components/{component}', [ProductController::class, 'removeComponent']);
        Route::get('/{product}/calculate-cost', [ProductController::class, 'calculateCost']);

        // variants
        Route::post('/{product}/variants', [ProductVariantController::class, 'store']);
        Route::put('/variants/{variant}', [ProductVariantController::class, 'update']);
        Route::delete('/{product}/variants/{variant}', [ProductVariantController::class, 'destroy']);
        Route::post('/{product}/variants/generate', [ProductController::class, 'generateVariants']);

        // images
        Route::post('/{product}/images', [ProductImageController::class, 'store']);
        Route::post('/{product}/media-library/attach', [MediaLibraryController::class, 'attach']);
        Route::delete('/{product}/media-library/images/{image}', [MediaLibraryController::class, 'destroyImage']);
        Route::delete('/{product}/images/{image}/{variant}', [ProductImageController::class, 'destroy']);
        Route::patch('/{product}/images/{image}/{variant}/main', [ProductImageController::class, 'setMain']);

        Route::delete('/{product}/images/{image}', [ProductImageController::class, 'deleteImg']);

        Route::post('/{product}/variants/{variant}/images', [ProductVariantController::class, 'addImages']);
        Route::delete('/{product}/variants/{variant}/images/{image}', [ProductVariantController::class, 'destroyImage']);

        Route::group(['prefix' => 'order', 'as' => 'order.'], function () {
            Route::get('/list', [ProductOrderController::class, 'getOrderedProducts']);
            // Изменить порядок конкретного товара
            Route::post('{product}/order', [ProductOrderController::class, 'updateOrder']);
            // Инициализировать порядок для всех товаров (только один раз!)
            Route::post('/initialize', [ProductOrderController::class, 'initializeOrders']);
        });

        //  маршруты для характеристик
        Route::group(['prefix' => 'attributes', 'as' => 'attributes.'], function () {
            Route::post('{product}/absorbency', [ProductAttributeController::class, 'updateAbsorbency']);
            Route::post('{product}', [ProductAttributeController::class, 'updateAttributes']);
            Route::post('bulk/update', [ProductAttributeController::class, 'bulkUpdateAttributes']);
        });

    });

    Route::group(['prefix' => 'discounts', 'as' => 'discounts.'], function () {
        Route::get('/', [DiscountController::class, 'index']);
        Route::post('/', [DiscountController::class, 'store']);
        Route::post('/{discount}/duplicate', [DiscountController::class, 'duplicate'])->name('duplicate');
        Route::put('/{discount}', [DiscountController::class, 'update']);
        Route::delete('/{discount}', [DiscountController::class, 'destroy']);
    });

    Route::group(['prefix' => 'clients'], function () {

        Route::put('/update-profile', [ClientController::class, 'update_profile'])->withoutMiddleware('staff');
        Route::put('/update-delivery-address', [ClientController::class, 'update_delivery_address'])->withoutMiddleware('staff');

        Route::get('/', [ClientController::class, 'index']);
        Route::get('/{client}', [ClientController::class, 'show'])->name('show');
        Route::post('/', [ClientController::class, 'store'])->name('store');
        //            Route::get('/{client}/edit', [ClientController::class, 'edit'])->name('edit');
        Route::put('/{client}', [ClientController::class, 'update'])->name('update');
        Route::delete('/{client}', [ClientController::class, 'destroy'])->name('destroy');
        Route::get('/{client}/contacts', [ClientContactController::class, 'index']);
        Route::post('/{client}/contacts/primary', [ClientContactController::class, 'makePrimary']);
    });

    Route::prefix('orders')->name('orders.')->group(function () {
        Route::get('/', [OrderController::class, 'index'])->name('index');
        Route::post('/', [OrderController::class, 'store'])->name('store');
        // Справочник для формы заказа в админке. Должен идти до /{order},
        // чтобы "payment-methods" не интерпретировался как идентификатор.
        // Коды совпадают с двумя способами оплаты в чекауте витрины.
        Route::get('/payment-methods', static function () {
            return response()->json([
                'success' => true,
                'data' => collect(config('free_shipping.payment_methods', []))
                    ->map(fn (string $label, string $value) => compact('value', 'label'))
                    ->values()
                    ->all(),
            ]);
        })->name('payment-methods');
        Route::get('/stats', [OrderStatsController::class, 'stats'])->name('stats');
        Route::get('/user', [OrderController::class, 'getUserOrders'])->withoutMiddleware('staff');
        Route::get('/yandex-delivery/analytics', [\App\Http\Controllers\Api\Admin\YandexDeliveryAnalyticsController::class, 'summary'])->name('yandex.analytics');
        Route::get('/yandex-delivery/export', [\App\Http\Controllers\Api\Admin\YandexDeliveryAnalyticsController::class, 'export'])->name('yandex.export');

        // Покупателю — только свой заказ (canView), нужен странице «Спасибо за заказ».
        Route::get('/{order}', [OrderController::class, 'show'])->name('show')->withoutMiddleware('staff');
        Route::get('/{order}/view', [OrderViewController::class, 'show'])->name('view');
        Route::post('/{order}/moysklad/sync', [OrderViewController::class, 'syncMoySklad'])->name('moysklad.sync');
        Route::post('/{order}/yandex-delivery/create', [OrderViewController::class, 'createYandexDelivery'])->name('yandex.create');
        Route::post('/{order}/yandex-delivery/cancel', [OrderViewController::class, 'cancelYandexDelivery'])->name('yandex.cancel');
        Route::post('/{order}/cdek-delivery/create', [OrderViewController::class, 'createCdekDelivery'])->name('cdek.create');
        Route::post('/{order}/cdek-delivery/cancel', [OrderViewController::class, 'cancelCdekDelivery'])->name('cdek.cancel');
        Route::get('/{order}/cdek-delivery/waybill', [OrderViewController::class, 'cdekWaybill'])->name('cdek.waybill');
        Route::get('/{order}/cdek-delivery/barcode', [OrderViewController::class, 'cdekBarcode'])->name('cdek.barcode');
        Route::get('/{order}/pochta/shipment', [\App\Http\Controllers\Api\Admin\PochtaShipmentController::class, 'show'])->name('pochta.show');
        Route::post('/{order}/pochta/address-check', [\App\Http\Controllers\Api\Admin\PochtaShipmentController::class, 'checkAddress'])->name('pochta.address-check');
        Route::get('/{order}/pochta/postamats', [\App\Http\Controllers\Api\Admin\PochtaShipmentController::class, 'postamats'])->name('pochta.postamats');
        Route::post('/{order}/pochta/tariff', [\App\Http\Controllers\Api\Admin\PochtaShipmentController::class, 'tariff'])->name('pochta.tariff');
        Route::post('/{order}/pochta/shipment', [\App\Http\Controllers\Api\Admin\PochtaShipmentController::class, 'store'])->name('pochta.store');
        Route::delete('/{order}/pochta/shipment', [\App\Http\Controllers\Api\Admin\PochtaShipmentController::class, 'destroy'])->name('pochta.destroy');
        Route::get('/{order}/pochta/forms', [\App\Http\Controllers\Api\Admin\PochtaShipmentController::class, 'forms'])->name('pochta.forms');
        Route::put('/{order}', [OrderController::class, 'update'])->name('update');
        Route::delete('/{order}', [OrderController::class, 'destroy'])->name('destroy');

        // Дополнительные действия
        Route::put('/{order}/status', [OrderController::class, 'updateStatus'])->name('update-status');
        Route::post('/{order}/cancel', [OrderController::class, 'cancel'])->name('cancel');
        Route::post('/{order}/refund-payment', [OrderController::class, 'refundPayment'])->name('refund-payment');
        Route::post('/{order}/refunds', [OrderController::class, 'refund'])->name('refunds');
        Route::post('/{order}/topup', [OrderController::class, 'requestTopup'])->name('topup.request');
        Route::delete('/{order}/topup', [OrderController::class, 'cancelTopup'])->name('topup.cancel');
        Route::post('/{order}/items', [OrderController::class, 'addItems'])->name('add-items');
        Route::delete('/{order}/items/{item}', [OrderController::class, 'removeItem'])->name('remove-item');
        Route::post('/{order}/send-email', [OrderController::class, 'sendEmail'])->name('send-email');
        Route::post('/{order}/duplicate', [OrderController::class, 'duplicate'])->name('duplicate');
        Route::post('/{order}/apply-discount', [OrderController::class, 'applyDiscount'])->name('apply-discount');
        Route::delete('/{order}/discount', [OrderController::class, 'removeDiscount'])->name('remove-discount');
        Route::post('/{order}/manual-discounts', [OrderController::class, 'addManualDiscount'])->name('manual-discounts.store');
        Route::delete('/{order}/manual-discounts/{discount}', [OrderController::class, 'removeManualDiscount'])->whereNumber('discount')->name('manual-discounts.destroy');

        // DeliveryMethodController
        Route::get('/delivery-methods', [DeliveryMethodController::class, 'index']);

    });

    // Почта России: заказы к отправке, партии, документы (PochtaShipmentController).
    Route::prefix('pochta')->name('pochta.')->group(function () {
        $controller = \App\Http\Controllers\Api\Admin\PochtaShipmentController::class;
        Route::get('/shipments', [$controller, 'index'])->name('shipments');
        Route::post('/shipments/sync', [$controller, 'syncStatuses'])->name('shipments.sync');
        Route::get('/settings', [$controller, 'settings'])->name('settings');
        Route::post('/settings', [$controller, 'saveSettings'])->name('settings.save');
        Route::get('/batches', [$controller, 'batches'])->name('batches');
        Route::post('/batches', [$controller, 'createBatch'])->name('batches.create');
        Route::post('/batches/{batch:name}/sending-date', [$controller, 'sendingDate'])->name('batches.sending-date');
        Route::post('/batches/{batch:name}/refresh', [$controller, 'refresh'])->name('batches.refresh');
        Route::post('/batches/{batch:name}/checkin', [$controller, 'checkin'])->name('batches.checkin');
        Route::post('/batches/{batch:name}/return', [$controller, 'returnToBacklog'])->name('batches.return');
        Route::post('/hidden', [$controller, 'hide'])->name('hidden.store');
        Route::delete('/hidden/{order}', [$controller, 'unhide'])->name('hidden.destroy');
        Route::get('/batches/{batch:name}/f103', [$controller, 'f103'])->name('batches.f103');
        Route::get('/batches/{batch:name}/package', [$controller, 'package'])->name('batches.package');
    });

    // Маршруты, доступные только администраторам
    // Управление пользователями
    Route::prefix('users')->name('users.')->group(function () {
        Route::get('/', [UserController::class, 'index']);
        // Лёгкий список менеджеров для select-фильтров (id+name).
        // Регистрируем ДО роутов с {user}/{id}, чтобы 'managers' не попал в плейсхолдер.
        Route::get('/managers', [UserController::class, 'managers'])->name('managers');
        Route::post('/', [UserController::class, 'store']);
        Route::put('/{user}', [UserController::class, 'update']);
        Route::delete('/{user}', [UserController::class, 'destroy']);
        Route::put('/{user}/update-password', [UserController::class, 'updatePassword']);
        Route::get('/deleted', [UserController::class, 'indexDeleted']);
        Route::get('/{id}/restore', [UserController::class, 'restore']);
        Route::delete('{id}/forceDestroy', [UserController::class, 'forceDestroy']);
    });

    // Управление ролями и разрешениями (только для супер-админа)
    Route::prefix('/roles')->group(function () {
        Route::get('/with-permissions', [RoleController::class, 'index']);
        Route::get('/', [RoleController::class, 'all_roles']);
        Route::get('/permissions', [RoleController::class, 'all_permissions']);
        Route::post('/', [RoleController::class, 'store']);
        Route::put('/{role}', [RoleController::class, 'update']);
    });

    //        // Задачи
    Route::prefix('tasks')->name('tasks.')->group(function () {
        Route::get('/', [TaskController::class, 'index']);
        Route::post('/', [TaskController::class, 'store']);
        Route::put('/{task}', [TaskController::class, 'update']);
        Route::delete('/{task}', [TaskController::class, 'destroy']);

        Route::post('/{task}/complete', [TaskController::class, 'complete']);

    });

    // Статусы задач
    Route::prefix('task-statuses')->group(function () {
        Route::get('/', [TaskStatusController::class, 'index']);
        Route::post('/', [TaskStatusController::class, 'store']);
        Route::put('/{status}', [TaskStatusController::class, 'update']);
        Route::delete('/{status}', [TaskStatusController::class, 'destroy']);
        Route::post('/reorder', [TaskStatusController::class, 'reorder']);
    });

    // приоритеты задач
    Route::prefix('task-priorities')->group(function () {
        Route::get('/', [TaskPriorityController::class, 'index']);
        Route::post('/', [TaskPriorityController::class, 'store'])->name('store');
        Route::put('/{priority}', [TaskPriorityController::class, 'update'])->name('update');
        Route::delete('/{priority}', [TaskPriorityController::class, 'destroy'])->name('destroy');
    });

    // Метки задач
    Route::prefix('task-labels')->group(function () {
        Route::get('/', [TaskLabelController::class, 'index']);
        Route::post('/', [TaskLabelController::class, 'store']);
        Route::put('/{label}', [TaskLabelController::class, 'update']);
        Route::delete('/{label}', [TaskLabelController::class, 'destroy']);
    });

    // Маршруты для управления доставкой
    Route::prefix('delivery')->name('delivery.')->group(function () {
        // Методы доставки
        Route::get('/methods', [DeliveryMethodController::class, 'index'])->name('methods.index');
        Route::get('/methods/admin', [DeliveryMethodController::class, 'get_all_delivery_methods'])->name('methods.index');
        Route::get('/services/filter', [DeliveryMethodController::class, 'filter_services'])->name('services.filter');
        Route::get('/methods/{method}', [DeliveryMethodController::class, 'show'])->name('methods.show');
        Route::post('/methods', [DeliveryMethodController::class, 'store'])->name('methods.store');
        Route::put('/methods/{method}', [DeliveryMethodController::class, 'update'])->name('methods.update');
        Route::delete('/methods/{method}', [DeliveryMethodController::class, 'destroy'])->name('methods.destroy');

        Route::post('/methods/countries/{method}', [DeliveryCountryController::class, 'assignCountries']);
        //
        //            // Зоны доставки
        Route::get('/methods/{method}/zones', [DeliveryZoneController::class, 'index'])->name('zones.index');
        Route::post('/methods/{method}/zones', [DeliveryZoneController::class, 'store'])->name('zones.store');
        Route::put('/zones/{zone}', [DeliveryZoneController::class, 'update'])->name('zones.update');
        Route::delete('/zones/{zone}', [DeliveryZoneController::class, 'destroy'])->name('zones.destroy');

        // Тарифы доставки
        Route::get('/zones/{zone}/rates', [DeliveryRateController::class, 'index'])->name('rates.index');
        Route::post('/zones/{zone}/rates', [DeliveryRateController::class, 'store'])->name('rates.store');
        Route::put('/rates/{rate}', [DeliveryRateController::class, 'update'])->name('rates.update');
        Route::delete('/rates/{rate}', [DeliveryRateController::class, 'destroy'])->name('rates.destroy');

        // Отправления
        Route::get('/shipments', [ShipmentController::class, 'index'])->name('shipments.index');
        Route::put('/shipments/{shipment}', [ShipmentController::class, 'update'])->name('shipments.update');
        Route::get('/shipments/{shipment}/print-label', [ShipmentController::class, 'printLabel'])->name('shipments.print-label');
        Route::post('/shipments/{shipment}/cancel', [ShipmentController::class, 'cancel'])->name('shipments.cancel');
    });

    // Бесплатная доставка: гибкие правила (Настройки → Бесплатная доставка).
    // См. docs/tasks/free-shipping.md
    Route::prefix('free-shipping-rules')->name('free-shipping-rules.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\Admin\FreeShippingRuleController::class, 'index'])->name('index');
        // options ДО /{rule}, иначе «options» попадёт в биндинг модели.
        Route::get('/options', [\App\Http\Controllers\Api\Admin\FreeShippingRuleController::class, 'options'])->name('options');
        Route::get('/products', [\App\Http\Controllers\Api\Admin\FreeShippingRuleController::class, 'products'])->name('products');
        Route::post('/', [\App\Http\Controllers\Api\Admin\FreeShippingRuleController::class, 'store'])->name('store');
        Route::get('/{rule}', [\App\Http\Controllers\Api\Admin\FreeShippingRuleController::class, 'show'])->name('show');
        Route::put('/{rule}', [\App\Http\Controllers\Api\Admin\FreeShippingRuleController::class, 'update'])->name('update');
        Route::post('/{rule}/toggle', [\App\Http\Controllers\Api\Admin\FreeShippingRuleController::class, 'toggle'])->name('toggle');
        Route::delete('/{rule}', [\App\Http\Controllers\Api\Admin\FreeShippingRuleController::class, 'destroy'])->name('destroy');
    });

    // SEO страниц без своей записи в базе (Настройки → SEO страниц)
    Route::get('/seo-pages', [\App\Http\Controllers\Api\Admin\SeoPageController::class, 'index']);
    Route::post('/seo-pages', [\App\Http\Controllers\Api\Admin\SeoPageController::class, 'store']);
    Route::put('/seo-pages/{seoPage}', [\App\Http\Controllers\Api\Admin\SeoPageController::class, 'update']);

    Route::prefix('/third-party-integrations')->group(function () {

        Route::prefix('/settings/')->group(function () {
            Route::get('/analytics', [AnalyticsSettingsController::class, 'getAnalyticsSettings']);
            Route::post('/analytics/yandex-metrika', [AnalyticsSettingsController::class, 'updateYandexMetrika']);
        });

        Route::prefix('/chats')->group(function () {
            Route::get('/telegram', [ChatsIntegrationController::class, 'getTelegramSettings']);
            Route::post('/telegram', [ChatsIntegrationController::class, 'telegram_integration']);
            Route::patch('/telegram/name', [ChatsIntegrationController::class, 'updateTelegramBotName']);
        });

        Route::prefix('/amnezia-vpn')->group(function () {
            Route::get('/', [AmneziaVpnController::class, 'show']);
            Route::patch('/', [AmneziaVpnController::class, 'update']);
            Route::post('/test', [AmneziaVpnController::class, 'test']);
        });

        Route::prefix('/vk')->group(function () {
            Route::post('/getVKSettings', [VKSettingsController::class, 'getVKSettings']);
            Route::post('configuration', [VKSettingsController::class, 'configuration']);
            Route::post('/test', [VKSettingsController::class, 'test']);

            Route::post('/webhook', [VKWebhookController::class, 'webhook']);
        });

        Route::prefix('/max')->group(function () {
            Route::get('/settings', [MaxSettingsController::class, 'index']);
            Route::post('/settings', [MaxSettingsController::class, 'store']);
            Route::post('/settings/test', [MaxSettingsController::class, 'testConnection']);

            Route::get('/webhook/url', [MaxSettingsController::class, 'getWebhookUrl']);
            Route::get('/webhook/subscriptions', [MaxSettingsController::class, 'getSubscriptions']);
            Route::post('/webhook/unregister', [MaxSettingsController::class, 'unregisterWebhook']);
            Route::post('/webhook/reregister', [MaxSettingsController::class, 'reregisterWebhook']);
        });

        Route::prefix('/mail')->group(function () {
            Route::post('/configuration', [ChatsIntegrationController::class, 'updateMailSettings']);
            Route::post('/getMailSettings', [ChatsIntegrationController::class, 'getMailSettings']);
            Route::get('/test', [ChatsIntegrationController::class, 'test_mail']);
        });

        Route::prefix('/cdek')->group(function () {
            Route::get('/settings', [CDEKController::class, 'settings']);
            Route::get('/tariffs', [CDEKController::class, 'tariffs']);
            Route::get('/warehouses', [CDEKController::class, 'warehouses']);
            Route::put('/settings', [CDEKController::class, 'saveSettings']);
            Route::post('/settings', [CDEKController::class, 'update_cdek_settings']);
        });
        Route::prefix('/yandex-delivery')->group(function () {
            Route::get('/settings', [YandexDeliverySettingsController::class, 'show']);
            Route::put('/settings', [YandexDeliverySettingsController::class, 'update']);
        });
        Route::prefix('/moysklad')->group(function () {
            Route::post('/settings', [MoySkladController::class, 'update_moy_sklad_settings']);
            Route::get('/products', [MoySkladController::class, 'get_products']);
            Route::get('/products/variants', [MoySkladController::class, 'get_product_variants']);
            Route::get('/products/stock', [MoySkladController::class, 'get_products_stock']);
            Route::get('/products/sync', [MoySkladController::class, 'sync_products']);
            Route::get('/currencies', [MoySkladController::class, 'get_currencies']);
            Route::get('/priceTypes', [MoySkladController::class, 'get_price_types']);
            Route::get('/units', [MoySkladController::class, 'get_units']);
            Route::get('/characteristics', [MoySkladController::class, 'get_characteristics']);
            //
            Route::get('/report/dashboard', [MoySkladController::class, 'report_dashboard']);
        });
    });
});
