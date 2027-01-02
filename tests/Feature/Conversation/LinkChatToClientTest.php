<?php

namespace Tests\Feature\Conversation;

use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use App\Services\Client\ClientContactService;
use App\Services\Notifications\CustomerChannelResolver;
use App\Services\Telegram\TelegramService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Привязка неизвестного чата к существующему клиенту и выбор основного контакта. */
class LinkChatToClientTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Event::fake([\App\Events\MessageCreated::class, \App\Events\ConversationUpdated::class]);
        Sanctum::actingAs(User::factory()->create());
    }

    private function client(array $profile = [], ?string $email = null): Client
    {
        $client = Client::create(['email' => $email ?? 'link-'.uniqid().'@example.test']);
        $client->profile()->create($profile + ['first_name' => 'Ирина', 'last_name' => 'Тестовая']);

        return $client->fresh();
    }

    private function chat(string $source, string $externalId, array $attrs = []): Conversation
    {
        return Conversation::create($attrs + [
            'source' => $source, 'external_id' => $externalId, 'status' => 'active',
            'last_message_at' => now(), 'unread_messages_count' => 0,
        ]);
    }

    private function link(Conversation $chat, Client $client)
    {
        return $this->postJson("/api/conversations/{$chat->id}/client", ['client_id' => $client->id]);
    }

    private function id(): string
    {
        return (string) random_int(8000000000, 8999999999);
    }

    public function test_scenario_1_work_phone_becomes_extra_and_can_be_made_main(): void
    {
        $client = $this->client(['phone' => '+7 (900) 000-11-22']);
        $chat = $this->chat('whatsapp', '123456789012345@lid', ['contact_phone' => '79000003344']);

        $this->link($chat, $client)->assertOk()->assertJsonPath('client.id', $client->id);

        $this->assertSame($client->id, $chat->fresh()->client_id);
        $this->assertSame('+7 (900) 000-11-22', $client->profile->fresh()->phone);
        $contact = $client->contacts()->sole();
        $this->assertSame(['phone', '+79000003344'], [$contact->type, $contact->value]);

        $this->postJson("/api/clients/{$client->id}/contacts/primary", ['type' => 'phone', 'contact_id' => $contact->id])
            ->assertOk()->assertJsonPath('client.profile.phone', '+79000003344');

        $this->assertSame('+79000003344', $client->profile->fresh()->phone);
        $this->assertSame('+7 (900) 000-11-22', $client->contacts()->sole()->value);
    }

    public function test_scenario_2_work_email_gets_letters_and_login_stays(): void
    {
        $client = $this->client();
        $login = $client->email;
        $work = 'work-'.uniqid().'@example.test';
        $this->link($this->chat('email', $work), $client)->assertOk();
        $resolver = app(CustomerChannelResolver::class);
        $this->assertSame($login, $resolver->recipientFor($client->fresh(), 'email'));

        $this->postJson("/api/clients/{$client->id}/contacts/primary", ['type' => 'email', 'contact_id' => $client->contacts()->value('id')])->assertOk();
        $this->assertSame($work, $resolver->recipientFor($client->fresh(), 'email'));
        $this->assertSame($login, $client->fresh()->email, 'вход на сайт не меняется');
        $this->assertSame($client->id, app(ClientContactService::class)->findByEmail(mb_strtoupper($work))?->id);

        $this->postJson("/api/clients/{$client->id}/contacts/primary", ['type' => 'email'])->assertOk();
        $this->assertSame($login, $resolver->recipientFor($client->fresh(), 'email'));
    }

    public function test_scenario_3_messenger_id_is_saved_and_used_for_notifications(): void
    {
        foreach (['telegram' => 'telegram_user_id', 'vk' => 'vk_user_id', 'max' => 'max_user_id'] as $source => $column) {
            $client = $this->client();
            $externalId = $this->id();
            $this->link($this->chat($source, $externalId), $client)->assertOk();

            $this->assertSame($externalId, (string) $client->profile->fresh()->{$column});
            $this->assertSame($externalId, app(CustomerChannelResolver::class)->recipientFor($client->fresh(), $source));
            $this->assertSame(0, $client->contacts()->count());
        }
    }

    public function test_client_without_profile_gets_one(): void
    {
        $client = Client::create(['email' => 'no-profile-'.uniqid().'@example.test']);
        $externalId = $this->id();
        $this->link($this->chat('telegram', $externalId), $client)->assertOk();

        $this->assertSame($externalId, $client->fresh()->profile->telegram_user_id);
    }

    public function test_second_telegram_keeps_its_own_chat(): void
    {
        [$first, $second] = [$this->id(), $this->id()];
        $client = $this->client(['telegram_user_id' => $first, 'telegram_chat_id' => $first]);
        $firstChat = $this->chat('telegram', $first, ['client_id' => $client->id]);
        $secondChat = $this->chat('telegram', $second);
        $this->link($secondChat, $client)->assertOk();

        $found = app(ClientContactService::class)->findByMessenger('telegram', $second);
        $this->assertSame($client->id, $found?->id);
        app(TelegramService::class)->findOrCreateConversationAndSendMessage((int) $second, $found->profile, 'со второго');
        $this->assertSame(0, $firstChat->messages()->count());
        $this->assertSame(1, $secondChat->messages()->count());

        $this->postJson("/api/clients/{$client->id}/contacts/primary", ['type' => 'telegram', 'contact_id' => $client->contacts()->value('id')])->assertOk();
        $this->assertSame($second, app(CustomerChannelResolver::class)->recipientFor($client->fresh(), 'telegram'));
        $this->assertSame($first, $client->contacts()->sole()->value);
    }

    public function test_messenger_of_another_client_is_refused_and_named(): void
    {
        $externalId = $this->id();
        $owner = $this->client(['vk_user_id' => $externalId]);
        $chat = $this->chat('vk', $externalId);

        $response = $this->link($chat, $this->client())->assertUnprocessable();

        $this->assertStringContainsString('№ '.$owner->id, $response->json('message'));
        $this->assertNull($chat->fresh()->client_id);
    }

    public function test_messenger_of_deleted_client_is_released(): void
    {
        $externalId = $this->id();
        $this->client(['vk_user_id' => $externalId])->delete();
        $client = $this->client();

        $this->link($this->chat('vk', $externalId), $client)->assertOk();
        $this->assertSame($externalId, (string) $client->profile->fresh()->vk_user_id);
    }

    public function test_email_of_another_client_links_chat_and_warns(): void
    {
        $owner = $this->client();
        $client = $this->client();
        $chat = $this->chat('email', $owner->email);

        $response = $this->link($chat, $client)->assertOk();

        $this->assertStringContainsString('№ '.$owner->id, $response->json('note'));
        $this->assertSame($client->id, $chat->fresh()->client_id);
        $this->assertSame(0, $client->contacts()->count());
    }

    public function test_deleted_client_and_hidden_whatsapp_number(): void
    {
        $deleted = $this->client();
        $deleted->delete();
        $chat = $this->chat('whatsapp', random_int(1, 9).'23456789012399@lid');
        $this->link($chat, $deleted)->assertUnprocessable();
        $this->assertNull($chat->fresh()->client_id);

        $client = $this->client(['phone' => '+79000001122']);
        $this->link($chat, $client)->assertOk();
        $this->assertSame(0, $client->contacts()->count());
        $this->getJson("/api/clients/{$client->id}/contacts")->assertOk()
            ->assertJsonFragment(['type' => 'whatsapp', 'value' => 'номер скрыт']);
    }

    public function test_suggestions_by_phone_email_and_name(): void
    {
        $byPhone = $this->client(['phone' => '8 (900) 765-43-21']);
        $byEmail = $this->client();
        $byName = $this->client(['first_name' => 'Аленазз', 'last_name' => 'Петровазз']);
        $chat = $this->chat('max', $this->id());
        Message::create([
            'conversation_id' => $chat->id, 'direction' => 'incoming', 'content_type' => 'text', 'status' => 'delivered',
            'content' => 'Мой номер +7 900 765 43 21, почта '.$byEmail->email, 'source_data' => ['sender_name' => 'Петровазз Аленазз'],
        ]);

        $rows = collect($this->getJson("/api/conversations/{$chat->id}/client-candidates")->assertOk()->json('data'))->keyBy('id');

        $this->assertSame(['телефон в переписке'], $rows[$byPhone->id]['matched_by']);
        $this->assertSame(['email в переписке'], $rows[$byEmail->id]['matched_by']);
        $this->assertSame(['ФИО'], $rows[$byName->id]['matched_by']);
    }

    public function test_search_by_all_client_data(): void
    {
        $telegram = $this->id();
        $client = $this->client([
            'first_name' => 'Еленаqq', 'last_name' => 'Смирноваqq', 'middle_name' => 'Владимировнаqq',
            'phone' => '+79005554433', 'telegram_user_id' => $telegram,
        ]);
        $client->contacts()->create(['type' => 'email', 'value' => 'extra-qq@example.test', 'normalized' => 'extra-qq@example.test']);
        $order = Order::create(['order_number' => 'LC-'.uniqid(), 'status' => 'new', 'payment_status' => 'pending', 'total_amount' => 1, 'client_id' => $client->id]);
        $chat = $this->chat('telegram', $this->id());

        foreach ([
            'Смирноваqq Еленаqq', 'еленаqq владимировнаqq смирноваqq', '8 (900) 555-44-33', '5554433', $client->email,
            'extra-qq@', $telegram, (string) $client->id, (string) $order->id,
        ] as $search) {
            $ids = collect($this->getJson("/api/conversations/{$chat->id}/client-candidates?search=".urlencode($search))->assertOk()->json('data'))->pluck('id');
            $this->assertTrue($ids->contains($client->id), "не найден по «{$search}»");
        }
        $this->getJson("/api/conversations/{$chat->id}/client-candidates?search=".urlencode('Смирноваqq Ольгаqq'))->assertJsonCount(0, 'data');
    }

    public function test_customer_token_has_no_access(): void
    {
        $customer = $this->client();
        $chat = $this->chat('telegram', $this->id());
        Sanctum::actingAs($customer);

        $this->getJson("/api/conversations/{$chat->id}/client-candidates?search=Ирина")->assertForbidden();
        $this->getJson("/api/clients/{$customer->id}/contacts")->assertForbidden();
        $this->postJson("/api/clients/{$customer->id}/contacts/primary", ['type' => 'email'])->assertForbidden();

        $victim = $this->client();
        $this->link($chat, $victim)->assertForbidden();
        $this->postJson("/api/conversations/{$chat->id}/client/create", $new = [
            'first_name' => 'А', 'last_name' => 'Б', 'phone' => '+79000009988', 'email' => 'new-'.uniqid().'@example.test',
        ])->assertForbidden();
        $this->assertNull($chat->fresh()->client_id);
        $this->assertNull($victim->profile->fresh()->telegram_user_id);
        $this->assertFalse(Client::where('email', $new['email'])->exists());
    }

    public function test_short_phone_does_not_pick_up_foreign_whatsapp_chat(): void
    {
        $chat = $this->chat('whatsapp', '79991234567@c.us');

        foreach (['0', '123'] as $phone) {
            $client = $this->client(['phone' => $phone]);
            $this->getJson("/api/conversations/by-client/{$client->id}")->assertOk();
            $this->assertNull($chat->fresh()->client_id);
        }
        $owner = $this->client(['phone' => '8 (999) 123-45-67']);
        $this->getJson("/api/conversations/by-client/{$owner->id}")->assertOk();
        $this->assertSame($owner->id, $chat->fresh()->client_id);
    }

    public function test_foreign_contact_cannot_be_made_primary(): void
    {
        $other = $this->client();
        $contact = $other->contacts()->create(['type' => ClientContact::PHONE, 'value' => '+79001112233', 'normalized' => '79001112233']);

        $this->postJson("/api/clients/{$this->client()->id}/contacts/primary", ['type' => 'phone', 'contact_id' => $contact->id])->assertNotFound();
    }
}
