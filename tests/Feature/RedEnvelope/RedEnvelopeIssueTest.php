<?php

namespace Tests\Feature\RedEnvelope;

use App\Jobs\IssueRedEnvelopeGiftJob;
use App\Jobs\SyncOrderToMoySkladJob;
use App\Models\Client;
use App\Models\NotificationDispatch;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\RedEnvelope;
use App\Models\RedEnvelopeGift;
use App\Models\RedEnvelopeIssue;
use App\Models\TaskPriority;
use App\Models\TaskStatus;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Notifications\Jobs\SendNotificationJob;
use App\Services\Notifications\NotificationConversationMirrorService;
use App\Services\Notifications\NotificationService;
use App\Services\RedEnvelope\RedEnvelopeIssueService;
use App\Services\RedEnvelope\RedEnvelopeNotificationService;
use App\Support\EmailBranding;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Акция «Красный конверт»: выдача подарка за оплаченный заказ. См. docs/tasks/red-envelope.md. */
class RedEnvelopeIssueTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        // 22 декабря 2026, полдень по Москве: внутри окна акции 21–24 декабря.
        $this->travelTo(Carbon::create(2026, 12, 22, 12, 0, 0, 'Europe/Moscow'));
        Bus::fake([SendNotificationJob::class, SyncOrderToMoySkladJob::class, IssueRedEnvelopeGiftJob::class]);
        // Заказы прошлых проверок и боевой конверт на сервере не должны влиять на тест.
        RedEnvelope::query()->update(['is_active' => false]);
    }

    /** Задача менеджеру создаётся, только если есть статус, приоритет и хотя бы один пользователь. */
    private function taskFixtures(): void
    {
        TaskStatus::firstOrCreate(['slug' => 'novyi'], ['name' => 'Новый', 'color' => '#111111', 'order' => 1, 'is_default' => false]);
        TaskPriority::firstOrCreate(['slug' => 'vysokii'], ['name' => 'Высокий', 'color' => '#111111', 'level' => 2]);
        User::factory()->create();
    }

    private function promo(string $code, int $amount): PromoCode
    {
        return PromoCode::create([
            'code' => $code.strtoupper(uniqid()),
            'description' => "Сертификат {$amount}",
            'discount_amount' => $amount,
            'discount_type' => 'fixed',
            'discount_behavior' => 'stack',
            'starts_at' => Carbon::create(2027, 1, 1, 0, 0, 0, 'Europe/Moscow'),
            'expires_at' => Carbon::create(2027, 1, 31, 23, 59, 59, 'Europe/Moscow'),
            'min_order_amount' => 3000,
            'is_active' => true,
            'customer_type' => PromoCode::CUSTOMER_TYPE_AUTHORIZED,
            'type' => 'all',
            'applies_to_all_products' => true,
            'applies_to_all_clients' => false,
            'template_type' => PromoCode::TEMPLATE_RED_ENVELOPE,
        ]);
    }

    /** @param  array<int, array{0:int, 1:int, 2?:int|null}>  $gifts  [номинал, вес, потолок] */
    private function envelope(array $gifts = [[500, 70], [1000, 20], [1500, 8], [3000, 2]], array $overrides = []): RedEnvelope
    {
        $envelope = RedEnvelope::create(array_merge([
            'name' => 'Тестовый конверт '.uniqid(),
            'starts_at' => Carbon::create(2026, 12, 21, 0, 0, 0, 'Europe/Moscow'),
            'ends_at' => Carbon::create(2026, 12, 24, 23, 59, 59, 'Europe/Moscow'),
            'paid_grace_minutes' => 60,
            'is_active' => true,
            'min_order_amount' => 4500,
            'email_link_url' => 'https://again8.ru/go/ws8dk83t',
            'email_button_label' => 'Выбрать бельё',
            'email_prize_text' => '25 декабря среди всех заказов акции разыграем два приза по 30 000 ₽.',
            'email_footnote' => 'Промокод действует один раз. Полные правила акции – на again8.ru.',
        ], $overrides));

        foreach ($gifts as $row) {
            [$amount, $weight] = $row;
            $limit = $row[2] ?? null;
            $envelope->gifts()->create([
                'promo_code_id' => $this->promo('RE'.$amount.'-', $amount)->id,
                'weight' => $weight,
                'drop_limit' => $limit,
                'email_subject' => "Внутри {$amount} ₽",
                'email_preheader' => 'Промокод заработает 1 января',
                'email_intro' => "{name}, спасибо за заказ! Внутри {$amount} ₽.",
                'email_body' => "Код написан так, чтобы его можно было скопировать.\nСпокойно дождись посылки.",
                'email_signoff' => 'С наступающим! Команда AGAIN',
                'email_image' => "red-envelope/certificate-{$amount}.jpg",
            ]);
        }

        return $envelope->fresh('gifts');
    }

    private function client(string $firstName = 'Анна', bool $verified = true): Client
    {
        $client = Client::create(['email' => 'buyer'.uniqid().'@example.com', 'verified_at' => $verified ? now() : null]);
        if ($firstName !== '') {
            UserProfile::create(['client_id' => $client->id, 'first_name' => $firstName]);
        }

        return $client;
    }

    private function order(Client $client, float $itemsTotal = 5000, array $overrides = []): Order
    {
        $order = Order::factory()->create(array_merge([
            'client_id' => $client->id,
            'status' => 'new',
            'payment_status' => 'paid',
            'paid_at' => now(),
            'created_at' => now()->subMinutes(30),
            'total_amount' => $itemsTotal + 300,
            'delivery_cost' => 300,
            'email' => $client->email,
            'view_token' => bin2hex(random_bytes(16)),
        ], $overrides));

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => Product::factory()->create(['name' => 'Трусики'])->id,
            'quantity' => 1,
            'price' => $itemsTotal,
            'discount' => 0,
        ]);

        return $order->fresh();
    }

    private function service(int ...$rolls): RedEnvelopeIssueService
    {
        $queue = $rolls;

        return new RedEnvelopeIssueService(function (int $min, int $max) use (&$queue): int {
            return count($queue) > 0 ? array_shift($queue) : $min;
        });
    }

    public function test_paid_order_over_the_threshold_gets_a_gift_and_an_email(): void
    {
        $envelope = $this->envelope();
        $client = $this->client();
        $order = $this->order($client, 4500);

        $issue = $this->service(1)->issueForOrder($order);
        app(RedEnvelopeNotificationService::class)->sendGift($issue);

        $this->assertNotNull($issue);
        $this->assertSame(RedEnvelopeIssue::STATUS_ISSUED, $issue->status);
        $this->assertSame($envelope->id, $issue->red_envelope_id);
        $gift = $envelope->gifts->first();
        $this->assertSame($gift->id, $issue->red_envelope_gift_id);
        $this->assertSame(1, $gift->fresh()->drops_count);
        $this->assertDatabaseHas('promo_code_client', ['promo_code_id' => $gift->promo_code_id, 'client_id' => $client->id]);

        Bus::assertDispatched(SendNotificationJob::class, 1);
        $job = Bus::dispatched(SendNotificationJob::class)->first();
        $data = (new \ReflectionClass($job))->getProperty('data')->getValue($job);
        $this->assertSame('Внутри 500 ₽', $data['subject']);
        $this->assertSame('red_envelope_gift', $data['type']);
        $this->assertStringContainsString('Анна, спасибо за заказ! Внутри 500 ₽.', $data['html']);
        $this->assertStringContainsString($gift->promoCode->code, $data['html']);
        $this->assertStringContainsString('С 1 по 31 января, на любой заказ от 3 000 ₽', $data['html']);
        $this->assertStringContainsString('/img/email/red-envelope/certificate-500.jpg', $data['html']);
        $this->assertStringContainsString('https://again8.ru/go/ws8dk83t', $data['html']);
        $this->assertStringContainsString('ВЫБРАТЬ БЕЛЬЁ', $data['html']);
        $this->assertStringContainsString('/promo-terms', $data['html']);
        $this->assertDatabaseHas('notification_dispatches', [
            'event_key' => 'red_envelope', 'entity_type' => 'red_envelope_issue', 'entity_id' => $issue->id, 'channel' => 'email',
        ]);
    }

    public function test_the_second_call_for_the_same_order_changes_nothing(): void
    {
        $envelope = $this->envelope();
        $order = $this->order($this->client());
        $service = $this->service(1, 1);

        $first = $service->issueForOrder($order);
        $second = $service->issueForOrder($order);
        app(RedEnvelopeNotificationService::class)->sendGift($first);
        app(RedEnvelopeNotificationService::class)->sendGift($second);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, RedEnvelopeIssue::where('order_id', $order->id)->count());
        $this->assertSame(1, (int) $envelope->gifts()->sum('drops_count'));
        Bus::assertDispatched(SendNotificationJob::class, 1);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ineligibleOrders')]
    public function test_orders_outside_the_conditions_get_nothing(string $case): void
    {
        $this->envelope();
        $client = $this->client();
        $order = match ($case) {
            'below_threshold' => $this->order($client, 4499),
            'created_before_start' => $this->order($client, 5000, ['created_at' => Carbon::create(2026, 12, 20, 23, 59, 0, 'Europe/Moscow')]),
            'paid_after_grace' => $this->order($client, 5000, ['paid_at' => Carbon::create(2026, 12, 25, 1, 0, 1, 'Europe/Moscow')]),
            'not_paid' => $this->order($client, 5000, ['payment_status' => 'pending', 'paid_at' => null]),
            'cancelled' => $this->order($client, 5000, ['status' => 'cancelled']),
            'no_client' => $this->order($client, 5000, ['client_id' => null]),
        };

        $this->assertNull($this->service(1)->issueForOrder($order));
        $this->assertSame(0, RedEnvelopeIssue::count());
    }

    public static function ineligibleOrders(): array
    {
        return [
            ['below_threshold'], ['created_before_start'], ['paid_after_grace'], ['not_paid'], ['cancelled'], ['no_client'],
        ];
    }

    public function test_a_late_confirmed_payment_inside_the_grace_period_still_participates(): void
    {
        $this->envelope();
        $order = $this->order($this->client(), 5000, [
            'created_at' => Carbon::create(2026, 12, 24, 23, 50, 0, 'Europe/Moscow'),
            'paid_at' => Carbon::create(2026, 12, 25, 0, 20, 0, 'Europe/Moscow'),
        ]);

        $this->assertNotNull($this->service(1)->issueForOrder($order));
    }

    public function test_an_inactive_or_not_started_envelope_does_nothing(): void
    {
        $this->envelope([[500, 1]], ['is_active' => false]);
        $this->envelope([[500, 1]], ['starts_at' => Carbon::create(2026, 12, 23, 0, 0, 0, 'Europe/Moscow')]);

        $this->assertNull($this->service(1)->issueForOrder($this->order($this->client())));
    }

    public function test_the_threshold_ignores_delivery_gift_items_and_gift_card_products(): void
    {
        $this->envelope();
        $client = $this->client();
        $order = $this->order($client, 4000, ['total_amount' => 9000, 'delivery_cost' => 5000, 'gift_card_amount' => 500]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => Product::factory()->create(['name' => 'Подарок акции'])->id, 'quantity' => 1, 'price' => 3000, 'is_gift' => true]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => Product::factory()->create(['name' => 'Подарочный сертификат'])->id, 'quantity' => 1, 'price' => 3000]);

        $this->assertSame(4000.0, $this->service()->qualifyingAmount($order->fresh()));
        $this->assertNull($this->service(1)->issueForOrder($order->fresh()));
    }

    public function test_the_weighted_pick_follows_the_weights(): void
    {
        $envelope = $this->envelope();
        $gifts = $envelope->gifts;

        // Веса 70/20/8/2: бросок 70 — первый, 71 — второй, 91 — третий, 100 — четвёртый.
        foreach ([70 => 0, 71 => 1, 91 => 2, 100 => 3] as $roll => $index) {
            $order = $this->order($this->client());
            $issue = $this->service($roll)->issueForOrder($order);
            $this->assertSame($gifts[$index]->id, $issue->red_envelope_gift_id, "бросок {$roll}");
        }
    }

    public function test_an_exhausted_gift_drops_out_and_the_rest_are_drawn(): void
    {
        $envelope = $this->envelope([[500, 70, 1], [1000, 20, null]]);
        [$first, $second] = $envelope->gifts->all();

        $one = $this->service(1)->issueForOrder($this->order($this->client()));
        $two = $this->service(1)->issueForOrder($this->order($this->client()));

        $this->assertSame($first->id, $one->red_envelope_gift_id);
        $this->assertSame($second->id, $two->red_envelope_gift_id);
        $this->assertSame(1, $first->fresh()->drops_count);
    }

    public function test_when_every_gift_is_exhausted_the_order_still_takes_part_without_a_gift(): void
    {
        $this->taskFixtures();
        $this->envelope([[500, 1, 1]]);
        $this->service(1)->issueForOrder($this->order($this->client()));

        $client = $this->client();
        $issue = $this->service(1)->issueForOrder($this->order($client));

        $this->assertSame(RedEnvelopeIssue::STATUS_NO_GIFT, $issue->status);
        $this->assertNull($issue->red_envelope_gift_id);
        $this->assertDatabaseMissing('promo_code_client', ['client_id' => $client->id]);

        app(RedEnvelopeNotificationService::class)->sendGift($issue);
        Bus::assertNotDispatched(SendNotificationJob::class);
        $this->assertDatabaseHas('tasks', ['order_id' => $issue->order_id, 'title' => 'Красный конверт: подарки исчерпаны']);
    }

    public function test_the_envelope_with_the_highest_matching_threshold_wins(): void
    {
        $this->envelope([[500, 1]], ['min_order_amount' => 4500]);
        $big = $this->envelope([[1000, 1]], ['min_order_amount' => 9000]);

        $this->assertSame($big->id, $this->service(1)->issueForOrder($this->order($this->client(), 9500))->red_envelope_id);
        $this->assertNotSame($big->id, $this->service(1)->issueForOrder($this->order($this->client(), 5000))->red_envelope_id);
    }

    public function test_the_same_code_twice_for_one_client_keeps_a_single_link(): void
    {
        $envelope = $this->envelope([[500, 1]]);
        $client = $this->client();

        $first = $this->service(1)->issueForOrder($this->order($client));
        $second = $this->service(1)->issueForOrder($this->order($client));

        $promoId = $envelope->gifts->first()->promo_code_id;
        $this->assertSame(1, \DB::table('promo_code_client')->where('promo_code_id', $promoId)->where('client_id', $client->id)->count());
        $this->assertNull($first->note);
        $this->assertSame('Этот код уже был у клиента', $second->note);
    }

    public function test_the_client_found_by_the_order_email_is_linked_too(): void
    {
        $envelope = $this->envelope([[500, 1]]);
        $byPhone = $this->client('Анна');
        $byEmail = $this->client('Анна');
        $order = $this->order($byPhone, 5000, ['email' => $byEmail->email]);

        $this->service(1)->issueForOrder($order);

        $promoId = $envelope->gifts->first()->promo_code_id;
        $this->assertDatabaseHas('promo_code_client', ['promo_code_id' => $promoId, 'client_id' => $byPhone->id]);
        $this->assertDatabaseHas('promo_code_client', ['promo_code_id' => $promoId, 'client_id' => $byEmail->id]);
    }

    public function test_an_order_without_an_email_is_issued_and_a_manager_task_is_created(): void
    {
        $this->taskFixtures();
        $this->envelope([[500, 1]]);
        $client = Client::create(['email' => null]);
        $order = $this->order($client, 5000, ['email' => null]);

        $issue = $this->service(1)->issueForOrder($order);
        app(RedEnvelopeNotificationService::class)->sendGift($issue);

        $this->assertSame(RedEnvelopeIssue::STATUS_ISSUED, $issue->status);
        $this->assertStringContainsString('Нет почты для письма', $issue->note);
        Bus::assertNotDispatched(SendNotificationJob::class);
        $this->assertDatabaseHas('tasks', ['order_id' => $order->id, 'title' => 'Красный конверт: нет почты для письма']);
    }

    public function test_the_email_has_no_name_login_hint_for_unverified_clients_and_uses_the_order_email(): void
    {
        $envelope = $this->envelope([[500, 1]]);
        $client = $this->client('', verified: false);
        $order = $this->order($client, 5000, ['email' => 'order-mail@example.com']);

        $issue = $this->service(1)->issueForOrder($order);
        app(RedEnvelopeNotificationService::class)->sendGift($issue);

        $job = Bus::dispatched(SendNotificationJob::class)->first();
        $reflection = new \ReflectionClass($job);
        $this->assertSame('order-mail@example.com', $reflection->getProperty('recipientId')->getValue($job));
        $html = $reflection->getProperty('data')->getValue($job)['html'];
        $this->assertStringContainsString('Спасибо за заказ! Внутри 500 ₽.', $html);
        $this->assertStringNotContainsString('{name}', $html);
        $this->assertStringContainsString('Чтобы применить промокод, войди в личный кабинет по этой почте.', $html);
        $this->assertSame($envelope->gifts->first()->promoCode->code, $issue->gift->promoCode->code);
    }

    public function test_the_gift_email_keeps_the_footer_but_has_no_unsubscribe_note(): void
    {
        $this->envelope([[500, 1]]);
        $order = $this->order($this->client());

        $issue = $this->service(1)->issueForOrder($order);
        app(RedEnvelopeNotificationService::class)->sendGift($issue);

        $job = Bus::dispatched(SendNotificationJob::class)->first();
        $html = (new \ReflectionClass($job))->getProperty('data')->getValue($job)['html'];
        // Подвал на месте: сайт, описание, соцсети.
        $this->assertStringContainsString('Умное бельё и косметика', $html);
        $this->assertStringContainsString('vk.com/again8ru', $html);
        // Это служебное письмо, сноски про отписку от рекламы в нём нет.
        $this->assertStringNotContainsString('рекламные письма', $html);
        $this->assertStringNotContainsString('отписаться', $html);
        $this->assertStringNotContainsString(EmailBranding::UNSUBSCRIBE_PLACEHOLDER, $html);
    }

    /** Выдаёт подарок и отправляет письмо; возвращает запись журнала и запись об отправке. */
    private function issueWithLetter(): array
    {
        $this->envelope([[500, 1]]);
        $order = $this->order($this->client());
        $issue = $this->service(1)->issueForOrder($order);
        app(RedEnvelopeNotificationService::class)->sendGift($issue);
        $dispatch = NotificationDispatch::query()->where('event_key', 'red_envelope')->where('entity_id', $issue->id)->firstOrFail();

        return [$issue, $dispatch];
    }

    /** Меняет статус отправки напрямую в базе (как это делает SendNotificationJob), не опираясь на устаревший объект. */
    private function markLetter(NotificationDispatch $dispatch, string $status): void
    {
        NotificationDispatch::query()->whereKey($dispatch->id)->update(['status' => $status]);
    }

    private function retryLetters(): array
    {
        return app(RedEnvelopeNotificationService::class)->retryFailedLetters();
    }

    public function test_a_failed_letter_is_retried_once_per_window_with_growing_pauses(): void
    {
        [, $dispatch] = $this->issueWithLetter();
        $this->markLetter($dispatch, 'failed');
        Bus::assertDispatchedTimes(SendNotificationJob::class, 1);

        // Раньше чем через 5 минут повтора нет.
        $this->travel(2)->minutes();
        $this->assertSame(0, $this->retryLetters()['retried']);

        // Через 5 минут: первая повторная отправка, запись снова в очереди.
        $this->travel(4)->minutes();
        $this->assertSame(1, $this->retryLetters()['retried']);
        Bus::assertDispatchedTimes(SendNotificationJob::class, 2);
        $this->assertSame('queued', $dispatch->fresh()->status);

        // Опять не ушло: в том же окне больше не пробуем.
        $this->markLetter($dispatch, 'failed');
        $this->travel(5)->minutes();
        $this->assertSame(0, $this->retryLetters()['retried']);

        // Следующее окно: 30 минут от выдачи.
        $this->travel(21)->minutes();
        $this->assertSame(1, $this->retryLetters()['retried']);
        Bus::assertDispatchedTimes(SendNotificationJob::class, 3);
    }

    public function test_the_retried_letter_carries_the_same_html_and_dispatch_id(): void
    {
        [$issue, $dispatch] = $this->issueWithLetter();
        $this->markLetter($dispatch, 'failed');
        $this->travel(6)->minutes();
        $this->retryLetters();

        $jobs = Bus::dispatched(SendNotificationJob::class);
        $this->assertCount(2, $jobs);
        $reflection = new \ReflectionClass($jobs->last());
        $data = $reflection->getProperty('data')->getValue($jobs->last());
        $this->assertSame($dispatch->id, $data['notification_dispatch_id']);
        $this->assertStringContainsString($issue->gift->promoCode->code, $data['html']);
        $this->assertSame($issue->email, $reflection->getProperty('recipientId')->getValue($jobs->last()));
    }

    public function test_a_queued_letter_is_left_alone_while_the_job_retries_a_stuck_one_is_resent_and_a_sent_one_never(): void
    {
        [, $dispatch] = $this->issueWithLetter();

        // Только что поставленное в очередь не трогаем, даже когда первое окно (5 минут) уже открылось.
        $this->travel(10)->minutes();
        $this->assertSame(0, $this->retryLetters()['retried']);

        // Задача отправки сама повторяет письмо до часа, поэтому через 31 минуту оно ещё не «застряло».
        $this->travel(21)->minutes();
        $this->assertSame(0, $this->retryLetters()['retried']);

        // Застряло в очереди дольше 90 минут (окно 30 минут уже открыто): отправляем заново.
        $this->travel(60)->minutes();
        $this->assertSame(1, $this->retryLetters()['retried']);

        // Отправленное успешно больше не трогаем, как бы ни шло время.
        $this->markLetter($dispatch, 'sent');
        $this->travel(500)->minutes();
        $this->assertSame(0, $this->retryLetters()['retried']);
    }

    public function test_a_letter_lost_to_a_mail_server_error_is_delivered_by_the_retry(): void
    {
        [, $dispatch] = $this->issueWithLetter();
        // Настоящие задача и канал отправки, почтовый сервер сначала отвечает 451.
        $runLastJob = function (): void {
            Bus::dispatched(SendNotificationJob::class)->last()
                ->handle(app(NotificationService::class), app(NotificationConversationMirrorService::class));
        };

        Mail::shouldReceive('html')->once()->andThrow(new \RuntimeException('451 4.3.0 Try again later'));
        $runLastJob();
        $this->assertSame('failed', $dispatch->fresh()->status);

        $this->travel(6)->minutes();
        $this->assertSame(1, $this->retryLetters()['retried']);

        Mail::shouldReceive('html')->once();
        $runLastJob();
        $this->assertSame('sent', $dispatch->fresh()->status);

        // Дальше письмо не повторяется.
        $this->travel(2000)->minutes();
        $this->assertSame(0, $this->retryLetters()['retried']);
    }

    public function test_revoked_and_mailless_issues_are_not_retried(): void
    {
        [$issue, $dispatch] = $this->issueWithLetter();
        $this->markLetter($dispatch, 'failed');
        $issue->update(['status' => RedEnvelopeIssue::STATUS_REVOKED]);
        $this->travel(10)->minutes();
        $this->assertSame(0, $this->retryLetters()['retried']);

        $issue->update(['status' => RedEnvelopeIssue::STATUS_ISSUED, 'email' => '']);
        $this->assertSame(0, $this->retryLetters()['retried']);
    }

    public function test_after_the_last_retry_fails_a_single_manager_task_is_created(): void
    {
        $this->taskFixtures();
        [$issue, $dispatch] = $this->issueWithLetter();
        $this->markLetter($dispatch, 'failed');

        // Последнее окно (24 часа): ещё одна попытка.
        $this->travel(1441)->minutes();
        $this->assertSame(1, $this->retryLetters()['retried']);
        $this->markLetter($dispatch, 'failed');

        // Сразу после неё задачи ещё нет, через час после последней попытки есть, и ровно одна.
        $this->assertSame(0, $this->retryLetters()['tasks']);
        $this->travel(61)->minutes();
        $this->assertSame(1, $this->retryLetters()['tasks']);
        $this->assertSame(0, $this->retryLetters()['tasks']);
        $this->assertSame(0, $this->retryLetters()['retried']);
        $this->assertSame(1, \App\Models\Task::query()->where('order_id', $issue->order_id)->where('title', 'Красный конверт: письмо не доставлено')->count());
    }

    public function test_the_retry_command_runs_and_reports_nothing_when_there_is_nothing_to_do(): void
    {
        $this->artisan('red-envelope:retry-letters')->assertExitCode(0);
    }

    public function test_paying_an_order_queues_the_issue_job(): void
    {
        $order = $this->order($this->client(), 5000, ['payment_status' => 'pending', 'paid_at' => null]);

        $order->update(['payment_status' => 'paid']);

        Bus::assertDispatched(IssueRedEnvelopeGiftJob::class, fn ($job) => $job->orderId === $order->id);
    }

    public function test_the_job_issues_the_gift_and_sends_the_email(): void
    {
        $this->envelope([[500, 1]]);
        $order = $this->order($this->client());

        (new IssueRedEnvelopeGiftJob($order->id))->handle(app(RedEnvelopeIssueService::class), app(RedEnvelopeNotificationService::class));
        (new IssueRedEnvelopeGiftJob($order->id))->handle(app(RedEnvelopeIssueService::class), app(RedEnvelopeNotificationService::class));

        $this->assertSame(1, RedEnvelopeIssue::where('order_id', $order->id)->count());
        Bus::assertDispatched(SendNotificationJob::class, 1);
    }

    public function test_the_gift_is_a_shared_code_only_for_linked_clients_in_the_cabinet(): void
    {
        $envelope = $this->envelope([[500, 1]]);
        $client = $this->client();
        $stranger = $this->client();
        $this->service(1)->issueForOrder($this->order($client));
        $promo = $envelope->gifts->first()->promoCode;

        \Laravel\Sanctum\Sanctum::actingAs($client);
        $mine = collect($this->getJson('/api/promo-code-clients/available-promo-codes?client_id='.$client->id)->assertOk()->json('data'));
        $this->assertTrue($mine->contains('code', $promo->code), 'сертификат виден в ЛК до начала действия');
        $row = $mine->firstWhere('code', $promo->code);
        $this->assertSame('2027-01-01T00:00:00', $row['starts_at']);
        $this->assertSame('2027-01-31T23:59:59', $row['expires_at']);
        $this->assertNull($row['notified_at']);

        \Laravel\Sanctum\Sanctum::actingAs($stranger);
        $theirs = collect($this->getJson('/api/promo-code-clients/available-promo-codes?client_id='.$stranger->id)->assertOk()->json('data'));
        $this->assertFalse($theirs->contains('code', $promo->code));
    }

    public function test_a_future_promo_that_is_not_a_certificate_stays_hidden_in_the_cabinet(): void
    {
        $client = $this->client();
        $promo = $this->promo('FUTURE', 300);
        $promo->update(['template_type' => 'regular']);
        \DB::table('promo_code_client')->insert(['promo_code_id' => $promo->id, 'client_id' => $client->id, 'created_at' => now(), 'updated_at' => now()]);

        \Laravel\Sanctum\Sanctum::actingAs($client);
        $codes = collect($this->getJson('/api/promo-code-clients/available-promo-codes?client_id='.$client->id)->json('data'))->pluck('code');

        $this->assertFalse($codes->contains($promo->code));
    }

    public function test_the_cart_does_not_accept_a_code_before_its_start_date(): void
    {
        $promo = $this->promo('CART', 500);
        $client = $this->client();
        \DB::table('promo_code_client')->insert(['promo_code_id' => $promo->id, 'client_id' => $client->id, 'created_at' => now(), 'updated_at' => now()]);

        \Laravel\Sanctum\Sanctum::actingAs($client);
        $this->getJson('/api/promo-codes/validate?'.http_build_query(['code' => $promo->code, 'product_ids' => [1 => [null]]]))
            ->assertStatus(400)
            ->assertJsonPath('code', 'PROMO_NOT_STARTED');
    }
}
