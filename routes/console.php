<?php

use App\Console\Commands\SyncEmailMessages;
use App\Console\Commands\CheckDiscountsValidity;
use App\Jobs\PollYandexDeliveryStatusesJob;
use App\Jobs\PollCdekDeliveryStatusesJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('discounts:check-validity', function () {
    $check_discount_validity = new CheckDiscountsValidity();
    $check_discount_validity->handle();
})->purpose('Activate and deactivate discounts')->everyMinute(); // у скидки есть время начала и окончания


Schedule::command('email:sync')->everyFiveMinutes();

// Резервный приём: используется, если Telegram временно не может доставить
// webhook до сервера. Не заменяет штатный webhook.
Schedule::command('telegram:poll-incoming')
    ->everyFifteenSeconds()
    // При аварийном завершении процесса не блокируем polling на стандартные
    // 24 часа: один запрос к Telegram занимает значительно меньше 2 минут.
    ->withoutOverlapping(2);

//Schedule::command('birthday:process')->daily();
Schedule::command('birthday:process')->dailyAt('10:00');

Schedule::command('giftcards:send-scheduled')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground();

// Каталог и остатки на витрине являются зеркалом МойСклад. Ручной запуск
// синхронизации оставлял варианты со старыми/пустыми остатками, из-за чего
// товары с наличием ошибочно попадали в «Скоро в продаже».
Schedule::command('moysklad:sync-catalog')
    ->everyTenMinutes()
    ->withoutOverlapping(15)
    ->runInBackground();

// Брошенные корзины: три касания через 2/24/48 ч от последней активности,
// без ограничения по часовому поясу. См.
// docs/tasks/abandoned-cart.md.
Schedule::command('cart:process-abandoned')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();

// Чистка пустых/протухших гостевых корзин (универсальная корзина) — раз в сутки.
// См. docs/tasks/universal-cart.md.
// Аудит-логи СДЭК и Яндекс.Доставки: успешные запросы хранятся 30 дней, ошибки 90.
Schedule::command('delivery-logs:prune')
    ->dailyAt('03:30')
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('cart:gc-guest-carts')
    ->dailyAt('04:30')
    ->withoutOverlapping()
    ->runInBackground();

// Автоотмена новых онлайн-заказов витрины через 2 часа, остальных через 2 часа — возвращает
// товар на склад МойСклад (если был списан через demand). Проверяет заказы
// в статусах "Новый" и "В работе" (см. docs/tasks/order-status-actualization.md).
Schedule::command('orders:remind-abandoned')->everyMinute()->withoutOverlapping();

// Страховка к Result URL Robokassa: пропущенные оплаты и статусы возвратов.
Schedule::command('robokassa:reconcile')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground();

// Письма «Красного конверта», которые не ушли из-за временного сбоя почты (451), отправляются ещё раз.
Schedule::command('red-envelope:retry-letters')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('orders:cancel-unpaid')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground();

// У NDD Platform API нет вебхуков: обновляем незавершённые заявки опросом.
Schedule::job(new PollYandexDeliveryStatusesJob())
    ->everyTenMinutes()
    ->withoutOverlapping();

Schedule::job(new PollCdekDeliveryStatusesJob())
    ->everyTenMinutes()
    ->withoutOverlapping();

// Возвраты CloudPayments, которые банк ещё не подтвердил (СБП асинхронный): итог берём у CloudPayments, клиент получает
// сообщение только после подтверждения, а отказ банка попадает менеджерам. Пока таких возвратов нет, запросов нет.
Schedule::command('cloudpayments:sync-refunds')
    ->everyTwoMinutes()
    ->withoutOverlapping(10);

// Почта России: статусы и треки отправлений (и тех, что отправлены в её кабинете), принятым — трек в заказ и «Отгружен».
Schedule::command('pochta:sync-batches')
    ->everyTenMinutes()
    ->withoutOverlapping(15);
