<?php

namespace Tests\Feature\Notifications;

use App\Console\Commands\BirthdayDiscountCommand;
use App\Models\Client;
use App\Models\PromoCode;
use App\Models\UserProfile;
use App\Services\Notifications\Jobs\SendNotificationJob;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

class BirthdayDiscountCommandTest extends TestCase
{
    use DatabaseTransactions;

    private function clientWithChannels(): Client
    {
        $client = Client::create(['email' => 'birthday@example.com']);
        UserProfile::create([
            'client_id' => $client->id,
            'first_name' => 'Ирина',
            'telegram_user_id' => 123456,
            'max_user_id' => 234567,
            'vk_user_id' => 345678,
        ]);

        return $client->fresh('profile');
    }

    public function test_birthday_notification_uses_all_transactional_channels(): void
    {
        Bus::fake([SendNotificationJob::class]);

        $this->invokeProtected('sendBirthdayNotification', $this->clientWithChannels()->profile);

        Bus::assertDispatched(SendNotificationJob::class, 4);
    }

    public function test_birthday_reminder_uses_all_transactional_channels(): void
    {
        Bus::fake([SendNotificationJob::class]);

        $promoCode = new PromoCode;

        $this->invokeProtected('sendReminderNotification', $this->clientWithChannels(), $promoCode);

        Bus::assertDispatched(SendNotificationJob::class, 4);
    }

    /** Связка клиента с промокодом на ДР, выданная $daysAgo дней назад в обычное время запуска. */
    private function issuedLink(PromoCode $promo, Client $client, int $daysAgo, bool $birthday = true): int
    {
        return DB::table('promo_code_client')->insertGetId([
            'promo_code_id' => $promo->id,
            'client_id' => $client->id,
            'birthday_discount' => $birthday,
            'notified_at' => now()->subDays($daysAgo)->setTime(10, 0, 5),
            'reminder_sent' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function birthdayPromo(): PromoCode
    {
        return PromoCode::create([
            'code' => 'BDAY'.strtoupper(uniqid()),
            'discount_amount' => 500,
            'discount_type' => 'fixed',
            'is_active' => true,
            'type' => 'all',
            'applies_to_all_clients' => false,
            'applies_to_all_products' => true,
            'template_type' => 'birthday',
        ]);
    }

    private function plainClient(): Client
    {
        return Client::create(['email' => 'bday-'.uniqid().'@example.com']);
    }

    public function test_reminder_goes_out_on_the_last_day_shown_to_the_client(): void
    {
        Bus::fake([SendNotificationJob::class]);
        Carbon::setTestNow('2030-06-20 10:00:00');
        $promo = $this->birthdayPromo();

        $dayBefore = $this->issuedLink($promo, $this->plainClient(), 5);
        $lastDay = $this->issuedLink($promo, $this->clientWithChannels(), 6);

        $this->artisan('birthday:process')->assertSuccessful();

        $this->assertSame(0, (int) DB::table('promo_code_client')->where('id', $dayBefore)->value('reminder_sent'));
        $this->assertSame(1, (int) DB::table('promo_code_client')->where('id', $lastDay)->value('reminder_sent'));
        Bus::assertDispatched(SendNotificationJob::class, 4);
    }

    public function test_link_is_removed_only_after_the_last_day(): void
    {
        Bus::fake([SendNotificationJob::class]);
        Carbon::setTestNow('2030-06-20 10:00:00');
        $promo = $this->birthdayPromo();

        $lastDay = $this->issuedLink($promo, $this->plainClient(), 6);
        $expired = $this->issuedLink($promo, $this->plainClient(), 7);
        $missedEarlier = $this->issuedLink($promo, $this->plainClient(), 30);
        $notBirthday = $this->issuedLink($promo, $this->plainClient(), 30, false);

        $this->artisan('birthday:process')->assertSuccessful();

        $left = DB::table('promo_code_client')
            ->whereIn('id', [$lastDay, $expired, $missedEarlier, $notBirthday])
            ->orderBy('id')->pluck('id')->all();

        $this->assertSame([$lastDay, $notBirthday], $left);
    }

    private function clientBornOn(string $birthday): Client
    {
        $client = $this->plainClient();
        UserProfile::create(['client_id' => $client->id, 'first_name' => 'Анна', 'birthday' => $birthday]);

        return $client;
    }

    private function birthdayLinks(Client $client): \Illuminate\Support\Collection
    {
        return DB::table('promo_code_client')->where('client_id', $client->id)->where('birthday_discount', true)->get();
    }

    /** Дата рождения заполнена позже, чем за 3 дня: код выдаётся, а последний день остаётся «ДР + 3». */
    public function test_client_who_filled_birthday_late_still_gets_the_code(): void
    {
        Bus::fake([SendNotificationJob::class]);
        Carbon::setTestNow('2030-06-20 10:00:05');
        $this->birthdayPromo();

        $expected = [
            '1990-06-24' => null,         // ещё рано
            '1990-06-23' => '2030-06-20', // ровно за 3 дня
            '1990-06-21' => '2030-06-18', // завтра
            '1990-06-20' => '2030-06-17', // сегодня
            '1990-06-17' => '2030-06-14', // последний день
            '1990-06-16' => null,         // срок вышел
        ];
        $clients = [];
        foreach (array_keys($expected) as $birthday) {
            $clients[$birthday] = $this->clientBornOn($birthday);
        }

        $this->artisan('birthday:process')->assertSuccessful();

        foreach ($expected as $birthday => $issueDate) {
            $dates = $this->birthdayLinks($clients[$birthday])
                ->map(fn ($link) => Carbon::parse($link->notified_at)->toDateString())->all();
            $this->assertSame($issueDate ? [$issueDate] : [], $dates, "ДР {$birthday}");
        }

        // По одному письму на клиента: у выданного в последний день нет второго письма-напоминания
        Bus::assertDispatched(SendNotificationJob::class, 4);
    }

    public function test_code_is_issued_once_and_removed_after_the_last_day(): void
    {
        Bus::fake([SendNotificationJob::class]);
        $this->birthdayPromo();
        $onTime = $this->clientBornOn('1990-06-23');
        $late = $this->clientBornOn('1990-06-18');

        // Время запуска чуть «плывёт», как на сервере
        foreach (['2030-06-20 10:00:08', '2030-06-21 10:00:04', '2030-06-25 10:00:09', '2030-06-26 10:00:04'] as $run) {
            Carbon::setTestNow($run);
            $this->artisan('birthday:process')->assertSuccessful();
            $this->assertCount(1, $this->birthdayLinks($onTime), $run);
            $this->assertCount($run < '2030-06-22' ? 1 : 0, $this->birthdayLinks($late), $run);
        }

        Carbon::setTestNow('2030-06-27 10:00:04');
        $this->artisan('birthday:process')->assertSuccessful();
        $this->assertCount(0, $this->birthdayLinks($onTime));

        // Вовремя: письмо и напоминание. Поздно (выдан за день до конца): письмо и напоминание.
        Bus::assertDispatched(SendNotificationJob::class, 4);
    }

    public function test_profile_of_a_deleted_client_does_not_stop_the_others(): void
    {
        Bus::fake([SendNotificationJob::class]);
        Carbon::setTestNow('2030-06-20 10:00:05');
        $this->birthdayPromo();

        \Illuminate\Support\Facades\Schema::disableForeignKeyConstraints();
        DB::table('user_profiles')->insert([
            'client_id' => 999999999, 'first_name' => 'Нет', 'birthday' => '1990-06-23',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\Schema::enableForeignKeyConstraints();
        $client = $this->clientBornOn('1990-06-23');

        $this->artisan('birthday:process')->assertSuccessful();

        $this->assertCount(1, $this->birthdayLinks($client));
    }

    public function test_message_matches_the_moment_of_issue(): void
    {
        Bus::fake([SendNotificationJob::class]);
        Carbon::setTestNow('2030-06-20 10:00:05');
        $this->birthdayPromo();
        foreach (['1990-06-23', '1990-06-21', '1990-06-20', '1990-06-18'] as $birthday) {
            $this->clientBornOn($birthday);
        }

        $this->artisan('birthday:process')->assertSuccessful();

        $messages = Bus::dispatched(SendNotificationJob::class)->map(function ($job) {
            foreach ((array) $job as $value) {
                if (is_string($value) && str_contains($value, 'поздравляет')) {
                    return $value;
                }
            }

            return '';
        })->implode("\n---\n");

        $this->assertSame(1, substr_count($messages, 'за 3 дня до дня рождения и 3 дня после него'));
        $this->assertSame(2, substr_count($messages, 'с предстоящим днем рождения'));
        $this->assertSame(1, substr_count($messages, 'вас с днем рождения'));
        $this->assertSame(1, substr_count($messages, 'с прошедшим днем рождения'));
        $this->assertStringContainsString('до 24.06.2030 включительно', $messages);
        $this->assertStringContainsString('до 23.06.2030 включительно', $messages);
        $this->assertStringContainsString('до 21.06.2030 включительно', $messages);
    }

    private function invokeProtected(string $method, mixed ...$arguments): void
    {
        $reflection = new ReflectionMethod(BirthdayDiscountCommand::class, $method);
        $reflection->setAccessible(true);
        $reflection->invoke(app(BirthdayDiscountCommand::class), ...$arguments);
    }
}
