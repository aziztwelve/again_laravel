<?php

namespace Tests\Feature\RedEnvelope;

use App\Models\Client;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\RedEnvelope;
use App\Models\RedEnvelopeDraw;
use App\Models\RedEnvelopeIssue;
use App\Models\TaskPriority;
use App\Models\TaskStatus;
use App\Models\User;
use App\Services\RedEnvelope\RedEnvelopeDrawService;
use App\Services\RedEnvelope\RedEnvelopeIssueService;
use App\Services\RedEnvelope\RedEnvelopeMailBuilder;
use App\Services\RedEnvelope\RedEnvelopeRevokeService;
use App\Services\Notifications\Jobs\SendNotificationJob;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Акция «Красный конверт», этап Б: отзыв сертификата, проверка после возврата и правки, розыгрыш, письма и картинки. */
class RedEnvelopeStageBTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 12, 22, 12, 0, 0, 'Europe/Moscow'));
        Bus::fake([SendNotificationJob::class, \App\Jobs\SyncOrderToMoySkladJob::class, \App\Jobs\IssueRedEnvelopeGiftJob::class]);
        RedEnvelope::query()->update(['is_active' => false]);
    }

    private function client(): Client
    {
        $client = Client::create(['email' => 'b-'.uniqid().'@example.com', 'verified_at' => now()]);

        return $client;
    }

    private function envelope(int $amount = 500, ?int $limit = null): RedEnvelope
    {
        $envelope = RedEnvelope::create([
            'name' => 'Конверт Б '.uniqid(), 'starts_at' => Carbon::create(2026, 12, 21, 0, 0, 0, 'Europe/Moscow'),
            'ends_at' => Carbon::create(2026, 12, 24, 23, 59, 59, 'Europe/Moscow'), 'paid_grace_minutes' => 60,
            'is_active' => true, 'min_order_amount' => 4500, 'email_button_label' => 'Выбрать',
        ]);
        $promo = PromoCode::create([
            'code' => 'B'.$amount.strtoupper(uniqid()), 'discount_amount' => $amount, 'discount_type' => 'fixed',
            'discount_behavior' => 'stack', 'starts_at' => Carbon::create(2027, 1, 1), 'expires_at' => Carbon::create(2027, 1, 31, 23, 59, 59),
            'min_order_amount' => 3000, 'is_active' => true, 'type' => 'all', 'customer_type' => 'authorized',
            'applies_to_all_clients' => false, 'applies_to_all_products' => true, 'template_type' => PromoCode::TEMPLATE_RED_ENVELOPE,
        ]);
        $envelope->gifts()->create([
            'promo_code_id' => $promo->id, 'weight' => 1, 'drop_limit' => $limit,
            'email_subject' => 'Тема', 'email_intro' => '{name}, спасибо за заказ!', 'email_body' => 'Текст', 'email_signoff' => 'Команда AGAIN',
            'email_image' => 'red-envelope/certificate-500.jpg',
        ]);

        return $envelope->fresh('gifts');
    }

    private function order(Client $client, float $items = 5000, array $overrides = []): Order
    {
        $order = Order::factory()->create(array_merge([
            'client_id' => $client->id, 'status' => 'new', 'payment_status' => 'paid', 'paid_at' => now(),
            'created_at' => now()->subMinutes(30), 'total_amount' => $items, 'delivery_cost' => 0, 'email' => $client->email,
        ], $overrides));
        OrderItem::create([
            'order_id' => $order->id, 'product_id' => Product::factory()->create(['name' => 'Трусики'])->id,
            'quantity' => 1, 'price' => $items, 'discount' => 0,
        ]);

        return $order->fresh();
    }

    private function issue(Order $order): RedEnvelopeIssue
    {
        return app(RedEnvelopeIssueService::class)->issueForOrder($order);
    }

    private function link(RedEnvelope $envelope, Client $client): bool
    {
        return DB::table('promo_code_client')->where('promo_code_id', $envelope->gifts->first()->promo_code_id)->where('client_id', $client->id)->exists();
    }

    private function taskFixtures(): void
    {
        TaskStatus::firstOrCreate(['slug' => 'novyi'], ['name' => 'Новый', 'color' => '#111111', 'order' => 1, 'is_default' => false]);
        TaskPriority::firstOrCreate(['slug' => 'vysokii'], ['name' => 'Высокий', 'color' => '#111111', 'level' => 2]);
        User::factory()->create();
    }

    // ── отзыв

    public function test_cancelling_the_order_revokes_the_certificate_and_unlinks_the_client(): void
    {
        $envelope = $this->envelope(limit: 5);
        $client = $this->client();
        $order = $this->order($client);
        $issue = $this->issue($order);
        $this->assertTrue($this->link($envelope, $client));
        $this->assertSame(1, $envelope->gifts->first()->fresh()->drops_count);

        $order->update(['status' => 'cancelled']);

        $issue->refresh();
        $this->assertSame(RedEnvelopeIssue::STATUS_REVOKED, $issue->status);
        $this->assertSame('Заказ отменён', $issue->revoke_reason);
        $this->assertNotNull($issue->revoked_at);
        $this->assertFalse($this->link($envelope, $client));
        $this->assertSame(0, $envelope->gifts->first()->fresh()->drops_count, 'слот потолка освобождается');
    }

    public function test_a_used_certificate_is_not_revoked(): void
    {
        $envelope = $this->envelope();
        $client = $this->client();
        $order = $this->order($client);
        $issue = $this->issue($order);
        $envelope->gifts->first()->promoCode->usages()->create(['client_id' => $client->id, 'order_id' => $this->order($client, 100)->id, 'discount_amount' => 500]);

        $order->update(['status' => 'cancelled']);

        $issue->refresh();
        $this->assertSame(RedEnvelopeIssue::STATUS_ISSUED, $issue->status);
        $this->assertStringContainsString('уже потрачен', $issue->note);
        $this->assertTrue($this->link($envelope, $client));
    }

    public function test_a_shared_code_link_stays_while_another_order_of_the_client_holds_it(): void
    {
        $envelope = $this->envelope();
        $client = $this->client();
        $first = $this->order($client);
        $second = $this->order($client);
        $one = $this->issue($first);
        $two = $this->issue($second);
        $this->assertTrue($this->link($envelope, $client));

        $first->update(['status' => 'cancelled']);
        $this->assertSame(RedEnvelopeIssue::STATUS_REVOKED, $one->fresh()->status);
        $this->assertTrue($this->link($envelope, $client), 'второй заказ ещё держит сертификат');

        $second->update(['status' => 'cancelled']);
        $this->assertSame(RedEnvelopeIssue::STATUS_REVOKED, $two->fresh()->status);
        $this->assertFalse($this->link($envelope, $client));
    }

    public function test_a_kept_certificate_survives_a_cancellation(): void
    {
        $envelope = $this->envelope();
        $client = $this->client();
        $order = $this->order($client);
        $issue = $this->issue($order);

        app(RedEnvelopeRevokeService::class)->keep($issue);
        $order->update(['status' => 'cancelled']);

        $this->assertSame(RedEnvelopeIssue::STATUS_ISSUED, $issue->fresh()->status);
        $this->assertTrue($this->link($envelope, $client));
    }

    // ── возврат и правка

    public function test_a_return_status_flags_the_issue_and_creates_a_task_but_does_not_revoke(): void
    {
        $this->taskFixtures();
        $envelope = $this->envelope();
        $client = $this->client();
        $order = $this->order($client);
        $issue = $this->issue($order);

        $order->update(['status' => 'product_return']);

        $issue->refresh();
        $this->assertSame(RedEnvelopeIssue::STATUS_ISSUED, $issue->status);
        $this->assertTrue($issue->needs_review);
        $this->assertStringContainsString('Возврат товара', $issue->review_note);
        $this->assertTrue($this->link($envelope, $client));
        $this->assertDatabaseHas('tasks', ['order_id' => $order->id, 'title' => 'Красный конверт: решите судьбу сертификата']);
    }

    public function test_removing_goods_below_the_threshold_flags_the_issue_and_restoring_clears_it(): void
    {
        $this->taskFixtures();
        $this->envelope();
        $order = $this->order($this->client(), 5000);
        $issue = $this->issue($order);

        DB::table('order_items')->where('order_id', $order->id)->update(['price' => 3900]);
        $order->update(['total_amount' => 3900]);

        $issue->refresh();
        $this->assertTrue($issue->needs_review);
        $this->assertStringContainsString('Остаток товаров 3 900 ₽ меньше порога акции 4 500 ₽', $issue->review_note);

        DB::table('order_items')->where('order_id', $order->id)->update(['price' => 5000]);
        $order->refresh()->update(['total_amount' => 5000]);

        $this->assertFalse($issue->fresh()->needs_review);
    }

    public function test_a_manager_can_keep_or_revoke_a_flagged_certificate(): void
    {
        $this->taskFixtures();
        $envelope = $this->envelope();
        $client = $this->client();
        $order = $this->order($client);
        $issue = $this->issue($order);
        $order->update(['status' => 'product_return']);
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/red-envelope-issues/'.$issue->id.'/keep')->assertOk();
        $issue->refresh();
        $this->assertTrue($issue->keep);
        $this->assertFalse($issue->needs_review);

        $second = $this->issue($this->order($this->client()));
        $this->postJson('/api/red-envelope-issues/'.$second->id.'/revoke', ['reason' => 'брак не подтвердился'])
            ->assertOk()->assertJsonPath('outcome', 'revoked');
        $this->assertStringContainsString('брак не подтвердился', $second->fresh()->revoke_reason);
        $this->assertSame(RedEnvelopeIssue::STATUS_REVOKED, $second->fresh()->status);
    }

    public function test_a_customer_token_cannot_use_the_issue_and_raffle_endpoints(): void
    {
        $envelope = $this->envelope();
        $issue = $this->issue($this->order($this->client()));
        Sanctum::actingAs($this->client());

        $this->postJson('/api/red-envelope-issues/'.$issue->id.'/revoke')->assertForbidden();
        $this->postJson('/api/red-envelope-issues/'.$issue->id.'/keep')->assertForbidden();
        $this->getJson('/api/red-envelope-issues/by-order/'.$issue->order_id)->assertForbidden();
        $this->getJson('/api/red-envelopes/'.$envelope->id.'/participants')->assertForbidden();
        $this->postJson('/api/red-envelopes/'.$envelope->id.'/draw')->assertForbidden();
        $this->getJson('/api/red-envelopes/'.$envelope->id.'/draws')->assertForbidden();
        $this->postJson('/api/red-envelopes/preview-letter', ['promo_code_id' => 1])->assertForbidden();
        $this->postJson('/api/red-envelopes/email-images')->assertForbidden();
    }

    public function test_the_order_card_sees_the_participation(): void
    {
        $this->taskFixtures();
        $envelope = $this->envelope();
        $order = $this->order($this->client());
        $this->issue($order);
        $order->update(['status' => 'product_return']);
        Sanctum::actingAs(User::factory()->create());

        $row = $this->getJson('/api/red-envelope-issues/by-order/'.$order->id)->assertOk()->json('data.0');

        $this->assertSame($envelope->name, $row['envelope_name']);
        $this->assertTrue($row['needs_review']);
        $this->assertSame('issued', $row['status']);
        $this->assertEquals(5000, $row['items_amount']);
        $this->assertSame($envelope->gifts->first()->promoCode->code, $row['promo_code']);
    }

    // ── розыгрыш

    private function drawService(): RedEnvelopeDrawService
    {
        // Всегда первый кандидат: результат предсказуем.
        return new RedEnvelopeDrawService(fn (int $min, int $max): int => $min);
    }

    public function test_the_draw_numbers_participants_and_gives_one_prize_per_buyer(): void
    {
        $envelope = $this->envelope();
        $a = $this->client();
        $b = $this->client();
        $c = $this->client();
        $issues = [
            $this->issue($this->order($a)), $this->issue($this->order($a)), // 1, 2: один покупатель
            $this->issue($this->order($b)), $this->issue($this->order($c)), $this->issue($this->order($this->client())),
        ];

        $draw = $this->drawService()->draw($envelope, 2, 2);

        $this->assertSame(5, $draw->participants_count);
        $byPlace = collect($draw->result);
        $this->assertSame([1, 3], $byPlace->where('place', 'winner')->pluck('number')->values()->all(), 'заказ 2 того же покупателя пропущен');
        $this->assertSame([4, 5], $byPlace->where('place', 'reserve')->pluck('number')->values()->all());
        $this->assertSame([1, 2], $byPlace->where('place', 'winner')->pluck('position')->values()->all());
        $this->assertCount(5, $draw->participants);
        $this->assertSame([1, $issues[0]->id, $issues[0]->order_id, $a->id], $draw->participants[0]);
    }

    public function test_cancelled_returned_and_revoked_orders_do_not_take_part(): void
    {
        $envelope = $this->envelope();
        $kept = $this->issue($this->order($this->client()));
        $cancelled = $this->order($this->client());
        $this->issue($cancelled);
        $returned = $this->order($this->client());
        $this->issue($returned);

        $cancelled->update(['status' => 'cancelled']);
        DB::table('orders')->where('id', $returned->id)->update(['status' => 'return_payment']);

        $participants = $this->drawService()->participants($envelope);

        $this->assertSame([$kept->id], $participants->pluck('id')->all());
    }

    public function test_an_order_without_a_gift_still_takes_part(): void
    {
        $envelope = $this->envelope(limit: 1);
        $this->issue($this->order($this->client()));
        $noGift = $this->issue($this->order($this->client()));

        $this->assertSame(RedEnvelopeIssue::STATUS_NO_GIFT, $noGift->status);
        $this->assertCount(2, $this->drawService()->participants($envelope));
    }

    public function test_the_draw_refuses_when_there_are_not_enough_different_buyers(): void
    {
        $envelope = $this->envelope();
        $client = $this->client();
        $this->issue($this->order($client));
        $this->issue($this->order($client));

        $this->expectException(\DomainException::class);
        $this->drawService()->draw($envelope, 2, 0);
    }

    public function test_raffle_api_lists_draws_and_keeps_history(): void
    {
        $envelope = $this->envelope();
        foreach (range(1, 5) as $i) {
            $this->issue($this->order($this->client()));
        }
        $staff = User::factory()->create();
        Sanctum::actingAs($staff);

        $list = $this->getJson('/api/red-envelopes/'.$envelope->id.'/participants?per_page=3')->assertOk();
        $this->assertCount(3, $list->json('data'));
        $this->assertSame(5, $list->json('meta.total'));
        $this->assertSame(5, $list->json('meta.unique_buyers'));
        $this->assertSame(1, $list->json('data.0.number'));

        $this->postJson('/api/red-envelopes/'.$envelope->id.'/draw', ['winners' => 2, 'reserves' => 2])
            ->assertCreated()
            ->assertJsonPath('data.participants_count', 5)
            ->assertJsonCount(4, 'data.result')
            ->assertJsonPath('data.result.0.place', 'winner');

        $this->postJson('/api/red-envelopes/'.$envelope->id.'/draw')->assertCreated();
        $this->assertSame(2, RedEnvelopeDraw::where('red_envelope_id', $envelope->id)->count());
        $this->assertCount(2, $this->getJson('/api/red-envelopes/'.$envelope->id.'/draws')->assertOk()->json('data'));
        $this->assertSame($staff->id, RedEnvelopeDraw::latest('id')->first()->drawn_by);

        $this->postJson('/api/red-envelopes/'.$envelope->id.'/draw', ['winners' => 20])->assertStatus(422);
    }

    public function test_the_draw_api_answers_422_when_there_are_too_few_buyers(): void
    {
        $envelope = $this->envelope();
        $this->issue($this->order($this->client()));
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/red-envelopes/'.$envelope->id.'/draw', ['winners' => 2])
            ->assertStatus(422)->assertJsonPath('success', false);
        $this->assertSame(0, RedEnvelopeDraw::count());
    }

    // ── письма и картинки

    public function test_the_letter_preview_renders_unsaved_form_data(): void
    {
        $envelope = $this->envelope();
        Sanctum::actingAs(User::factory()->create());

        $response = $this->postJson('/api/red-envelopes/preview-letter', [
            'promo_code_id' => $envelope->gifts->first()->promo_code_id, 'name' => 'Анна', 'guest' => true,
            'email_subject' => 'Своя тема', 'email_intro' => '{name}, привет! Внутри {amount}.', 'email_body' => "Строка один\nСтрока два",
            'email_button_label' => 'Идём', 'email_link_url' => 'https://again8.ru/go/test', 'email_footnote' => 'Правила — на again8.ru.',
        ])->assertOk();

        $html = $response->json('data.html');
        $this->assertSame('Своя тема', $response->json('data.subject'));
        $this->assertStringContainsString('Анна, привет! Внутри 500 ₽.', $html);
        $this->assertStringContainsString('Строка один', $html);
        $this->assertStringContainsString('Строка два', $html);
        $this->assertStringContainsString('ИДЁМ', $html);
        $this->assertStringContainsString('https://again8.ru/go/test', $html);
        $this->assertStringContainsString('войди в личный кабинет', $html);
        $this->assertStringContainsString($envelope->gifts->first()->promoCode->code, $html);
    }

    public function test_an_email_image_can_be_uploaded_and_is_used_in_the_letter(): void
    {
        Storage::fake('public');
        Sanctum::actingAs(User::factory()->create());

        $response = $this->post('/api/red-envelopes/email-images', ['image' => \Illuminate\Http\UploadedFile::fake()->image('cert.jpg', 1240, 620)], ['Accept' => 'application/json'])
            ->assertCreated();

        $path = $response->json('path');
        $this->assertStringStartsWith('storage/red_envelope_emails/', $path);
        Storage::disk('public')->assertExists(substr($path, strlen('storage/')));
        $this->assertStringEndsWith('/'.$path, app(RedEnvelopeMailBuilder::class)->imageUrl($path));

        $this->post('/api/red-envelopes/email-images', ['image' => \Illuminate\Http\UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_the_image_url_accepts_a_file_name_a_storage_path_and_a_link(): void
    {
        $builder = app(RedEnvelopeMailBuilder::class);

        $this->assertStringEndsWith('/img/email/red-envelope/certificate-500.jpg', $builder->imageUrl('red-envelope/certificate-500.jpg'));
        $this->assertStringEndsWith('/storage/red_envelope_emails/a.jpg', $builder->imageUrl('storage/red_envelope_emails/a.jpg'));
        $this->assertSame('https://cdn.example.com/a.jpg', $builder->imageUrl('https://cdn.example.com/a.jpg'));
        $this->assertNull($builder->imageUrl(null));
    }

    public function test_the_full_form_creates_an_envelope_with_gifts_and_letter_texts(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $promo = PromoCode::create([
            'code' => 'FORM'.strtoupper(uniqid()), 'discount_amount' => 700, 'discount_type' => 'fixed', 'discount_behavior' => 'stack',
            'is_active' => true, 'type' => 'all', 'applies_to_all_clients' => false, 'applies_to_all_products' => true,
        ]);

        $response = $this->postJson('/api/red-envelopes', [
            'name' => 'Форма', 'starts_at' => '2026-12-21T00:00:00', 'ends_at' => '2026-12-24T23:59:00', 'min_order_amount' => 4500, 'is_active' => false,
            'gifts' => [[
                'promo_code_id' => $promo->id, 'weight' => 5, 'drop_limit' => 10, 'email_subject' => 'Тема', 'email_preheader' => 'Прехедер',
                'email_intro' => '{name}, привет', 'email_body' => 'Текст', 'email_signoff' => 'Подпись', 'email_image' => 'storage/red_envelope_emails/x.jpg',
            ]],
        ])->assertCreated();

        $gift = $response->json('data.gifts.0');
        $this->assertSame('Тема', $gift['email_subject']);
        $this->assertSame('storage/red_envelope_emails/x.jpg', $gift['email_image']);
        $this->assertSame(10, $gift['drop_limit']);
        $this->assertSame(100.0, (float) $gift['share_percent']);
    }
}
