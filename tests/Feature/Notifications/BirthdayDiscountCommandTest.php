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

    private function invokeProtected(string $method, mixed ...$arguments): void
    {
        $reflection = new ReflectionMethod(BirthdayDiscountCommand::class, $method);
        $reflection->setAccessible(true);
        $reflection->invoke(app(BirthdayDiscountCommand::class), ...$arguments);
    }
}
