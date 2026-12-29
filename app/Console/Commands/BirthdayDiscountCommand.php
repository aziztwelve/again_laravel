<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Models\PromoCode;
use App\Models\UserProfile;
use App\Services\Notifications\CustomerChannelResolver;
use App\Services\Notifications\Jobs\SendNotificationJob;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class BirthdayDiscountCommand extends Command
{
    protected $signature = 'birthday:process';

    protected $description = 'Обработать скидки на день рождения';

    /**
     * Через сколько дней после выдачи наступает последний день действия кода. Эту дату клиент видит
     * на карточке в профиле («Дата окончания»), и она входит в срок.
     */
    private const VALID_DAYS = 6;

    /** За сколько дней до дня рождения промокод выдаётся в обычном случае. */
    private const DAYS_BEFORE = 3;

    public function handle(): int
    {
        try {
            $this->info('🎂 Обработка скидок на день рождения...');

            // Шаг 1: Найти клиентов, у кого ДР через 3 дня или раньше (в том числе уже наступил, но срок ещё идёт)
            $this->findAndCreateBirthdayDiscounts();

            // Шаг 2: Отправить напоминание в последний день действия
            $this->sendReminderNotifications();

            // Шаг 3: Снять промокоды, срок которых вышел
            $this->removeBirthdayDiscounts();

            $this->info('✅ Обработка завершена успешно');

            return Command::SUCCESS;

        } catch (\Throwable $e) {
            Log::error('BirthdayDiscountCommand: Error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->error('❌ Ошибка при обработке: '.$e->getMessage());

            return Command::FAILURE;
        }
    }

    /**
     * Шаг 1: Выдать промокод тем, у кого сейчас идёт срок действия: от 3 дней до ДР до 3 дней после него.
     *
     * Обычно это клиенты, у кого ДР ровно через 3 дня. Остальные дни нужны тем, кто заполнил дату рождения позже:
     * сайт обещает за неё подарок, а при поиске ровно «через 3 дня» такой клиент не получал ничего.
     */
    protected function findAndCreateBirthdayDiscounts(): void
    {
        $today = Carbon::today();

        // «месяц-день» => дата ДР, для которой сегодня действует промокод
        $birthdays = [];
        for ($offset = self::DAYS_BEFORE - self::VALID_DAYS; $offset <= self::DAYS_BEFORE; $offset++) {
            $date = $today->copy()->addDays($offset);
            $birthdays[$date->format('m-d')] = $date;
        }

        $profiles = UserProfile::whereNotNull('birthday')
            ->whereIn(\DB::raw("DATE_FORMAT(birthday, '%m-%d')"), array_keys($birthdays))
            // Профиль мог остаться от удалённого клиента
            ->whereHas('client')
            ->with('client.profile')
            ->get();

        $this->info('📅 Найдено клиентов с ДР в сроке действия промокода: '.$profiles->count());

        foreach ($profiles as $profile) {
            try {

                // Проверяем есть ли уже промокод на ДР для этого клиента. Сравниваем по дате, без времени: у выданного
                // в последний день время выдачи уже раньше, чем «сейчас минус 6 дней».
                $alreadyIssued = \DB::table('promo_code_client')
                    ->where('client_id', $profile->client_id)
                    ->where('birthday_discount', true)
                    ->whereDate('notified_at', '>=', $today->copy()->subDays(self::VALID_DAYS)->toDateString())
                    ->exists();

                if ($alreadyIssued) {
                    $this->info("⏭️  Клиент #{$profile->client_id} уже имеет ДР промокод");

                    continue;
                }

                $birthday = $birthdays[Carbon::parse($profile->birthday)->format('m-d')];
                $issueDate = $birthday->copy()->subDays(self::DAYS_BEFORE);
                $lastDay = $issueDate->copy()->addDays(self::VALID_DAYS);

                // Получаем или создаём один промокод на ДР для всех клиентов
                $promoCode = $this->getBirthdayPromoCode();

                // От notified_at считается последний день (карточка в профиле, напоминание, снятие кода). При поздней
                // выдаче пишем положенную дату, а не сегодняшнюю, иначе срок вышел бы за 3 дня после ДР.
                $profile->client->promoCodes()->attach($promoCode->id, [
                    'birthday_discount' => true,
                    'notified_at' => $issueDate->copy()->setTimeFrom(Carbon::now()),
                    // Выдан в последний день: второе письмо «сегодня крайний день» следом не нужно
                    'reminder_sent' => $lastDay->isSameDay($today),
                ]);

                // Отправляем уведомление
                $this->sendBirthdayNotification($profile, $birthday, $lastDay);

                $this->info("✅ Клиент #{$profile->client_id} добавлен к ДР скидке");

            } catch (\Throwable $e) {
                Log::error('BirthdayDiscountCommand: Error creating discount', [
                    'client_id' => $profile->client_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Шаг 2: Отправить напоминание в последний день действия
     */
    protected function sendReminderNotifications(): void
    {
        // Только те, у кого последний день сегодня: в тексте напоминания сказано «сегодня крайний день»
        $issuedOn = Carbon::now()->subDays(self::VALID_DAYS)->toDateString();

        $clientPromoCodes = \DB::table('promo_code_client')
            ->where('birthday_discount', true)
            ->where('reminder_sent', false)
            ->whereDate('notified_at', $issuedOn)
            ->get();

        $this->info('📢 Найдено промокодов для напоминания: '.$clientPromoCodes->count());

        foreach ($clientPromoCodes as $record) {
            try {
                $client = Client::with('profile')->find($record->client_id);
                $promoCode = PromoCode::find($record->promo_code_id);

                if (! $client || ! $promoCode) {
                    continue;
                }

                // Проверяем использовал ли клиент промокод
                $used = \DB::table('promo_code_usages')
                    ->where('promo_code_id', $promoCode->id)
                    ->where('client_id', $client->id)
                    ->exists();

                if (! $used) {
                    // Отправляем напоминание
                    $this->sendReminderNotification($client, $promoCode);
                }

                // Отмечаем что напоминание отправлено
                \DB::table('promo_code_client')
                    ->where('id', $record->id)
                    ->update(['reminder_sent' => true]);

                $this->info("✅ Напоминание отправлено клиенту #{$client->id}");

            } catch (\Throwable $e) {
                Log::error('BirthdayDiscountCommand: Error sending reminder', [
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Шаг 3: Снять промокоды, срок которых вышел (на следующий день после последнего дня действия)
     */
    protected function removeBirthdayDiscounts(): void
    {
        // «Не позже», а не «ровно»: если запуск пропущен, связка снимется в следующий раз
        $lastExpiredIssueDate = Carbon::now()->subDays(self::VALID_DAYS + 1)->toDateString();

        $clientPromoCodes = \DB::table('promo_code_client')
            ->where('birthday_discount', true)
            ->whereDate('notified_at', '<=', $lastExpiredIssueDate)
            ->get();

        $this->info('🗑️  Найдено промокодов для удаления: '.$clientPromoCodes->count());

        foreach ($clientPromoCodes as $record) {
            \DB::table('promo_code_client')
                ->where('id', $record->id)
                ->delete();

            $this->info("✅ Промокод удалён для клиента #{$record->client_id}");
        }
    }

    /**
     * Получить или создать единый промокод на ДР
     */
    protected function getBirthdayPromoCode(): PromoCode
    {
        $today = Carbon::today();

        $promo = PromoCode::where('template_type', 'birthday')
            ->where('is_active', true)
            ->first();

        if ($promo) {
            return $promo;
        }

        // Создаём новый промокод на ДР
        return PromoCode::create([
            'code' => 'BIRTHDAY'.$today->format('Ymd'),
            'description' => 'Скидка на день рождения',
            'discount_amount' => 5, // 10% или 10 рублей (зависит от типа)
            'discount_type' => 'percentage', // или 'fixed'
            'discount_behavior' => 'stack',
            'starts_at' => $today,
            'expires_at' => $today->addDays(365),
            'max_uses' => null,
            'is_active' => true,
            'type' => 'all',
            'applies_to_all_products' => true,
            'applies_to_all_clients' => false,
            'template_type' => 'birthday',
        ]);
    }

    /**
     * Отправить уведомление о ДР скидке. При поздней выдаче вместо общего срока пишем точную последнюю дату.
     */
    protected function sendBirthdayNotification(UserProfile $profile, ?Carbon $birthday = null, ?Carbon $lastDay = null): void
    {
        $today = Carbon::today();
        $isLate = $birthday && $lastDay && $birthday->lt($today->copy()->addDays(self::DAYS_BEFORE));

        $occasion = match (true) {
            $isLate && $birthday->isSameDay($today) => 'с днем рождения',
            $isLate && $birthday->lt($today) => 'с прошедшим днем рождения',
            default => 'с предстоящим днем рождения',
        };

        $term = $isLate
            ? "Важно: промокод действует до {$lastDay->format('d.m.Y')} включительно!"
            : 'Важно: промокод действует за 3 дня до дня рождения и 3 дня после него!';

        $clientName = $profile->first_name ?? $profile->client->email;

        $frontendUrl = rtrim((string) config('app.frontend_url'), '/');
        $promoPageUrl = $frontendUrl.'/profile/sales';

        // Единый текст для всех утверждённых транзакционных каналов.
        $message = "Здравствуйте {$clientName}, наша команда «Again» от души поздравляет вас {$occasion}!\n\n".
            "Желаем вам отличного настроения, радости и улыбок! Также от нас — промокод на товары в нашем магазине в честь дня рождения.\n\n".
            "{$term} Не упустите оформить заказ по выгодной цене!\n\n".
            "🎁 Чтобы посмотреть и использовать ваш промокод, перейдите по ссылке:\n".
            "{$promoPageUrl}\n\n".
            'С уважением, команда «Again»';

        $this->dispatchToCustomerChannels(
            $profile->client,
            $message,
            'birthday_discount',
            'Поздравляем с днем рождения! 🎂'
        );

    }

    /**
     * Напоминание о последнем дне действия
     */
    protected function sendReminderNotification(Client $client, PromoCode $promoCode): void
    {
        $clientName = $client->profile?->first_name ?? $client->email;

        $frontendUrl = rtrim((string) config('app.frontend_url'), '/');
        $promoPageUrl = $frontendUrl.'/profile/sales';

        $message = "Здравствуйте {$clientName}!\n".
            "Напоминаем, что сегодня крайний день, когда вы можете воспользоваться своим промокодом на день рождения!\n".
            "Не упустите оформить заказ по выгодной цене!\n".
            "Посмотреть ваш промокод можно здесь: {$promoPageUrl}\n\n".
            'С уважением, команда «Again»';

        $this->dispatchToCustomerChannels(
            $client,
            $message,
            'birthday_discount_reminder',
            'Крайний день использования вашей скидки на ДР! ⏰'
        );

    }

    private function dispatchToCustomerChannels(Client $client, string $message, string $type, string $subject): void
    {
        $resolver = app(CustomerChannelResolver::class);

        foreach ($resolver->resolve($client) as $recipient) {
            SendNotificationJob::dispatch(
                $recipient['channel'],
                $recipient['recipient_id'],
                $message,
                [
                    'type' => $type,
                    'subject' => $subject,
                    'mirror_conversation' => [
                        'source' => $recipient['source'],
                        'external_id' => $recipient['recipient_id'],
                        'client_id' => $client->id,
                    ],
                ]
            );
        }
    }
}
