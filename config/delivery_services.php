<?php

/*
 * Актуальные службы доставки для фильтров списка заказов в админке.
 *
 * Ключ — стабильный идентификатор службы для фильтра. В `codes` перечислены
 * коды способов доставки из таблицы delivery_methods, которые относятся к
 * этой службе. Устаревшие коды Почты России (russian_post, russian_post_on_demand,
 * russian_post_deprecated) сюда не входят: заказов с ними нет.
 */

return [
    'cdek_pickup' => [
        'label' => 'Пункт выдачи СДЭК',
        'codes' => ['cdek_pickup'],
    ],
    'cdek_postamat' => [
        'label' => 'Постамат СДЭК',
        'codes' => ['cdek_postamat'],
    ],
    'cdek_courier' => [
        'label' => 'СДЭК: Курьерская доставка',
        'codes' => ['cdek_courier'],
    ],
    'yandex_pickup' => [
        'label' => 'Пункт самовывоза Яндекс.Доставки',
        'codes' => ['yandex_pickup'],
    ],
    'yandex_courier' => [
        'label' => 'Курьером Яндекс.Доставки',
        'codes' => ['yandex_courier'],
    ],
    'russian_post_office' => [
        'label' => 'Почта РФ: в отделение',
        'codes' => ['russian_post_office', 'russian_post_notification'],
    ],
    'russian_post_postamat' => [
        'label' => 'Почта РФ: Постамат',
        'codes' => ['russian_post_postamat'],
    ],
    'russian_post_courier' => [
        'label' => 'Почта РФ: Курьер',
        'codes' => ['russian_post_courier'],
    ],
    'international_pickup' => [
        'label' => 'Почта РФ: международная в пвз',
        'codes' => ['international_pickup'],
    ],
    'international_courier' => [
        'label' => 'Почта РФ: международная курьер',
        'codes' => ['international_courier'],
    ],
    'boxberry_courier' => [
        'label' => 'Курьером Boxberry',
        'codes' => ['boxberry_courier'],
    ],
    'boxberry_pickup' => [
        // Название как у способа доставки в заказах (delivery_methods.name), чтобы фильтр и таблица совпадали.
        'label' => 'Пункт самовывоза Boxberry',
        'codes' => ['boxberry_pickup'],
    ],
    // Способы без службы доставки: заказы с ними есть, и менеджерам нужно их находить.
    'courier' => [
        'label' => 'Курьером',
        'codes' => ['courier'],
    ],
    'email' => [
        'label' => 'Электронная почта',
        'codes' => ['email'],
    ],
    'none' => [
        'label' => 'Доставка не требуется',
        'codes' => ['none'],
    ],
];
