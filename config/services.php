<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'whatsapp' => [
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'token' => env('WHATSAPP_TOKEN'),
        // whatsapp-service (pm2) живёт на том же хосте, поэтому по умолчанию
        // обращаемся к нему напрямую по localhost: публичный домен для этого
        // не нужен и не должен участвовать (иначе переезд домена ломает отправку).
        'service_url' => rtrim((string) env('WHATSAPP_SERVICE_URL', 'http://127.0.0.1:3002'), '/'),
    ],

    'telegram-bot-api' => [
        'token' => env('TELEGRAM_BOT_TOKEN'),
    ],

    'max-bot-api' => [
        'token' => env('MAX_BOT_TOKEN'),
    ],

    'max' => [
        'bot_token' => env('MAX_BOT_TOKEN'),
        'webhook_url' => env('MAX_WEBHOOK_URL') ?: env('APP_URL'),
        'webhook_secret' => env('MAX_WEBHOOK_SECRET'),
    ],

    'yandex_delivery' => [
        'enabled' => env('YANDEX_DELIVERY_ENABLED', false),
        'mode' => env('YANDEX_DELIVERY_MODE', 'sandbox'),
        'token' => env('YANDEX_DELIVERY_TOKEN'),
        'platform_station_id' => env('YANDEX_DELIVERY_PLATFORM_STATION_ID'),
        'merchant_id' => env('YANDEX_DELIVERY_MERCHANT_ID'),
        'geocoder_key' => env('YANDEX_DELIVERY_GEOCODER_KEY'),
        // Буфер к сроку из оффера Яндекс.Доставки, который показываем покупателю.
        'delivery_date_offset_days' => (int) env('YANDEX_DELIVERY_DATE_OFFSET_DAYS', 2),
        // Трек = номер грузоместа (YD…) только у заказов, созданных с этого момента (время приложения, Europe/Moscow).
        // Заказы раньше остаются на номере партнёра LO-…. Пустое значение — для всех заказов (после замены старых).
        'package_tracking_from' => env('YANDEX_PACKAGE_TRACKING_FROM', '2026-11-18 15:20:00'),
        'base_url' => [
            'sandbox' => 'https://b2b.taxi.tst.yandex.net',
            'production' => 'https://b2b-authproxy.taxi.yandex.net',
        ],
        'packaging' => [
            'default' => [
                'weight' => 0.5,
                'length' => 0.2,
                'width' => 0.1,
                'height' => 0.1,
            ],
            'bulk_threshold' => 5,
        ],
        'logs_retention_days' => env('YANDEX_DELIVERY_LOGS_RETENTION_DAYS', 30),
    ],

    'cdek_delivery' => [
        'enabled' => env('CDEK_DELIVERY_ENABLED', false),
        'mode' => env('CDEK_DELIVERY_MODE', 'sandbox'),
        'account' => env('CDEK_DELIVERY_ACCOUNT'),
        'secure_password' => env('CDEK_DELIVERY_SECURE_PASSWORD'),
        'order_type' => (int) env('CDEK_DELIVERY_ORDER_TYPE', 1),
        'sender' => [
            'city_code' => env('CDEK_DELIVERY_SENDER_CITY_CODE'),
            'postal_code' => env('CDEK_DELIVERY_SENDER_POSTAL_CODE'),
            'address' => env('CDEK_DELIVERY_SENDER_ADDRESS'),
            'name' => env('CDEK_DELIVERY_SENDER_NAME'),
            'phone' => env('CDEK_DELIVERY_SENDER_PHONE'),
            'shipment_point' => env('CDEK_DELIVERY_SHIPMENT_POINT'),
        ],
        // По умолчанию вычисляется от APP_URL — отдельная env нужна только для
        // нестандартных схем (например приём колбэка на другом хосте).
        'webhook_url' => env('CDEK_DELIVERY_WEBHOOK_URL')
            ?: rtrim((string) env('APP_URL'), '/').'/api/public/webhooks/cdek',
        'base_url' => [
            'sandbox' => 'https://api.edu.cdek.ru',
            'production' => 'https://api.cdek.ru',
        ],
    ],

    // Почта России: API «Отправка» (otpravka.pochta.ru). Секреты — только в .env сервера.
    // Для каждого способа доставки перечислены виды отправлений, которые видит покупатель:
    // `mail_type` — «Вид РПО» из справочника API, `declared` — с объявленной ценностью (только по России).
    'pochta' => [
        'enabled' => env('POCHTA_ENABLED', false),
        'base_url' => env('POCHTA_BASE_URL', 'https://otpravka-api.pochta.ru'),
        'token' => env('POCHTA_TOKEN'),
        'login' => env('POCHTA_LOGIN'),
        'password' => env('POCHTA_PASSWORD'),
        // Индекс места приёма. Пусто — API берёт точку сдачи из профиля клиента.
        'index_from' => env('POCHTA_INDEX_FROM'),
        // Вес и габариты, если у товара они не заполнены (г и см).
        'default_package' => ['weight' => 80, 'length' => 26, 'width' => 21, 'height' => 4],
        'tariff_cache_minutes' => 10,
        // Таможенная декларация международных отправлений: код ТН ВЭД по умолчанию (в базе товаров его нет,
        // менеджер указывает его в форме) и страна происхождения (ISO-2).
        'customs' => ['tnved' => env('POCHTA_DEFAULT_TNVED'), 'country' => 'RU'],
        // Пока способы Почты России не открыты всем (POCHTA_PUBLIC=false), их видят только покупатели
        // с email из POCHTA_TESTER_EMAILS (через запятую). Покупатель должен быть авторизован.
        'public' => (bool) env('POCHTA_PUBLIC', false),
        'testers' => array_values(array_filter(array_map('trim', explode(',', (string) env('POCHTA_TESTER_EMAILS', ''))))),
        // Цена и срок для покупателя на сайте: дни к сроку Почты и НДС магазина к её тарифу (уже с НДС Почты). Меняются в
        // админке: «Почта России» → «Настройки» (delivery_services_settings, pochta.checkout). Сумма всегда округляется вверх до рубля.
        'checkout' => ['extra_days' => 0, 'vat_percent' => 0],
        // «Тип отправления» в модуле отправки админки: один список для всех заказов, в этом порядке.
        // scope: ru — по России, intl — за границу. to: address — до двери, office — отделение, postamat — почтомат;
        // без to — как выбрал покупатель (отделение или адрес). code — значение в форме (у отделения и почтомата
        // один mail_type). options — отметки, которые Почта принимает для вида (проверено вживую 8.12.2026 и 1.01.2027:
        // уведомления о вручении не принимаются ни к одному, «Осторожно» — только к «Посылке», лёгкий возврат — не для почтомата).
        'shipment_types' => [
            ['code' => 'ONLINE_COURIER', 'mail_type' => 'ONLINE_COURIER', 'name' => 'Курьер', 'scope' => 'ru', 'to' => 'address', 'declared' => true, 'courier' => true, 'options' => ['sms', 'completeness', 'no_return']],
            ['code' => 'POSTAMAT', 'mail_type' => 'ONLINE_PARCEL', 'name' => 'Постамат', 'scope' => 'ru', 'to' => 'postamat', 'declared' => true, 'combined' => true, 'options' => ['sms', 'completeness', 'no_return']],
            ['code' => 'ONLINE_PARCEL', 'mail_type' => 'ONLINE_PARCEL', 'name' => 'Доставка в отделение почты', 'scope' => 'ru', 'to' => 'office', 'declared' => true, 'options' => ['sms', 'completeness', 'no_return', 'easy_return']],
            ['code' => 'EMS_INTL', 'mail_type' => 'EMS', 'name' => 'Международный EMS', 'scope' => 'intl', 'to' => 'address', 'category' => 'ORDINARY'],
            ['code' => 'POSTAL_PARCEL_INTL', 'mail_type' => 'POSTAL_PARCEL', 'name' => 'Международный отделение', 'scope' => 'intl', 'to' => 'address', 'category' => 'ORDINARY'],
            ['code' => 'SMALL_PACKET', 'mail_type' => 'SMALL_PACKET', 'name' => 'Международный отделение, мелкий пакет', 'scope' => 'intl', 'to' => 'address', 'category' => 'ORDERED', 'max_mass' => 2000],
            // Создать можно, только когда Почта подключит вид к точке сдачи (1.01.2027: UNAVAILABLE_MAIL_TYPE); до этого он в списке неактивен.
            ['code' => 'ECOM_MARKETPLACE', 'mail_type' => 'ECOM_MARKETPLACE', 'name' => 'ЕКОМ Маркетплейс', 'scope' => 'ru', 'to' => 'office', 'declared' => true, 'point_data' => true, 'options' => []],
            ['code' => 'POSTAL_PARCEL', 'mail_type' => 'POSTAL_PARCEL', 'name' => 'Посылка', 'scope' => 'ru', 'declared' => true, 'options' => ['sms', 'fragile', 'completeness', 'no_return', 'easy_return']],
            ['code' => 'EMS', 'mail_type' => 'EMS', 'name' => 'EMS по России', 'scope' => 'ru', 'declared' => true, 'options' => ['sms', 'no_return', 'easy_return']],
        ],
        'methods' => [
            // `products` — виды, по которым доставку считает сайт (их видит покупатель). Виды для менеджера — ниже, shipment_types.
            'russian_post_office' => [
                'delivery_type' => 'office',
                'international' => false,
                'products' => [
                    ['mail_type' => 'ONLINE_PARCEL', 'name' => 'Посылка онлайн', 'declared' => true],
                ],
            ],
            // Категория «комбинированная»: с обычной Почта оценивает почтоматы нулём.
            'russian_post_postamat' => [
                'delivery_type' => 'postamat',
                'international' => false,
                'products' => [
                    ['mail_type' => 'ONLINE_PARCEL', 'name' => 'Постамат', 'declared' => true, 'combined' => true],
                ],
            ],
            'russian_post_courier' => [
                'delivery_type' => 'courier',
                'international' => false,
                'products' => [
                    ['mail_type' => 'ONLINE_COURIER', 'name' => 'Курьер онлайн', 'declared' => true, 'courier' => true],
                ],
            ],
            'international_pickup' => [
                'delivery_type' => 'international_pickup',
                'international' => true,
                'products' => [
                    ['mail_type' => 'SMALL_PACKET', 'name' => 'Мелкий пакет', 'category' => 'ORDERED', 'max_mass' => 2000],
                    ['mail_type' => 'POSTAL_PARCEL', 'name' => 'Посылка', 'category' => 'ORDINARY'],
                ],
            ],
            'international_courier' => [
                'delivery_type' => 'international_courier',
                'international' => true,
                'products' => [
                    ['mail_type' => 'EMS', 'name' => 'EMS', 'category' => 'ORDINARY'],
                ],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Публичные имена ботов/сообществ для deeplink-привязки чата
    |--------------------------------------------------------------------------
    |
    | Используются при построении диплинков (start/ref) для привязки переписки
    | из мессенджеров к клиенту/заказу. См. docs/tasks/messenger-deeplink-binding.md
    | и App\Services\Messaging\ChatBindingService::buildLinks().
    |
    */
    'messenger_deeplinks' => [
        // Telegram: https://t.me/<username>?start=<TOKEN>
        'telegram_bot' => env('TELEGRAM_BOT_USERNAME', 'againdev_test_bot'),
        // MAX: https://max.ru/<public_name>?start=<TOKEN>
        'max_bot' => env('MAX_BOT_PUBLIC_NAME', 'id4707052811_bot'),
        // VK: https://vk.me/<screen_name>?ref=<TOKEN> (по умолчанию public<community_id>)
        'vk_screen_name' => env('VK_SCREEN_NAME'),
    ],

    // Хранение аудит-логов обращений к API СДЭК и Яндекс.Доставки (команда delivery-logs:prune).
    'delivery_api_logs' => [
        'retention_days' => (int) env('API_LOG_RETENTION_DAYS', 30),
        'error_retention_days' => (int) env('API_LOG_ERROR_RETENTION_DAYS', 90),
    ],
];
