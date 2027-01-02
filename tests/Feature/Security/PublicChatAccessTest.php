<?php

namespace Tests\Feature\Security;

use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Models\Client;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Чат на сайте открывается без входа, поэтому доступ к нему — только по ключу из браузера посетителя. */
class PublicChatAccessTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([MessageCreated::class, ConversationUpdated::class]);
    }

    private function client(): Client
    {
        $client = Client::create(['email' => 'chat-'.uniqid().'@example.test']);
        $client->profile()->create(['first_name' => 'Анна', 'last_name' => 'Секретова', 'phone' => '+79000001122']);

        return $client;
    }

    private function chat(string $source, string $externalId, ?Client $client = null): Conversation
    {
        $chat = Conversation::create([
            'source' => $source, 'external_id' => $externalId, 'client_id' => $client?->id,
            'status' => 'active', 'last_message_at' => now(), 'unread_messages_count' => 1,
        ]);
        Message::create([
            'conversation_id' => $chat->id, 'direction' => 'outgoing', 'content_type' => 'text', 'status' => 'sent',
            'content' => 'секрет-'.$chat->id, 'source_data' => ['order_id' => 777001],
        ]);

        return $chat;
    }

    private function key(): string
    {
        return Str::lower(Str::random(22));
    }

    public function test_visitor_keeps_history_by_the_key_from_the_browser(): void
    {
        $key = $this->key();
        $chat = $this->chat('web_chat', $key, $client = $this->client());

        $response = $this->getJson("/api/public/conversations/client?source=web_chat&external_id={$key}")->assertOk()
            ->assertJsonPath('data.id', $chat->id)
            ->assertJsonPath('data.messages.0.content', 'секрет-'.$chat->id)
            ->assertJsonPath('data.channel', $chat->publicChannelName());

        foreach ([$client->email, '79000001122', '777001', $key] as $private) {
            $this->assertStringNotContainsString($private, $response->getContent());
        }
        $this->assertSame(['id', 'source', 'status', 'channel', 'messages'], array_keys($response->json('data')));
    }

    public function test_client_id_from_the_request_gives_nothing(): void
    {
        $victim = $this->client();
        $own = $this->chat('web_chat', $this->key(), $victim);

        $this->getJson("/api/public/conversations/client?client_id={$victim->id}")->assertUnprocessable();
        $response = $this->getJson("/api/public/conversations/client?client_id={$victim->id}&external_id={$this->key()}")->assertOk();
        $this->assertNotSame($own->id, $response->json('data.id'));
        $this->assertStringNotContainsString($victim->email, $response->getContent());
        $this->assertNull(Conversation::find($response->json('data.id'))->client_id);

        // Прежняя ошибка: переданный client_id перепривязывал чужой чат.
        $this->getJson("/api/public/conversations/client?client_id={$this->client()->id}&external_id={$own->external_id}")->assertOk();
        $this->assertSame($victim->id, $own->fresh()->client_id);
    }

    public function test_other_channels_cannot_be_read_by_email_or_messenger_id(): void
    {
        $email = 'long-address-'.uniqid().'@example.test';
        $this->chat('email', $email);
        $telegram = (string) random_int(8000000000, 8999999999);
        $this->chat('telegram', $telegram);
        $long = $this->key();
        $chat = $this->chat('whatsapp', $long);
        $count = Conversation::count();

        foreach (["source=email&external_id={$email}", "external_id={$email}", "source=telegram&external_id={$telegram}", "external_id={$telegram}", "source=whatsapp&external_id={$long}", 'external_id=', 'external_id[]=a'] as $query) {
            $body = $this->getJson("/api/public/conversations/client?{$query}")->assertUnprocessable()->getContent();
            $this->assertStringNotContainsString('секрет', json_encode(json_decode($body), JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame($count, Conversation::count());
        // Тот же ключ, но как чат сайта — это другой, пустой чат.
        $this->assertNotSame($chat->id, $this->getJson("/api/public/conversations/client?external_id={$long}")->assertOk()->json('data.id'));
    }

    public function test_reply_and_read_need_the_key_of_this_chat(): void
    {
        $key = $this->key();
        $chat = $this->chat('web_chat', $key);
        $emailChat = $this->chat('email', $address = 'mail-'.uniqid().'@example.test');

        foreach ([[$chat, []], [$chat, ['external_id' => $this->key()]], [$chat, ['external_id' => [$key]]], [$emailChat, ['external_id' => $address]]] as [$target, $body]) {
            $this->postJson("/api/public/conversations/{$target->id}/reply", $body + ['content' => 'взлом'])->assertNotFound();
            $this->postJson("/api/public/conversations/{$target->id}/read", $body)->assertNotFound();
            $this->assertSame(1, $target->messages()->count());
            $this->assertSame('sent', $target->messages()->value('status'));
            $this->assertSame(1, $target->fresh()->unread_messages_count);
        }

        $this->postJson("/api/public/conversations/{$chat->id}/reply", ['content' => 'Здравствуйте', 'external_id' => $key])->assertCreated()
            ->assertJsonPath('data.content', 'Здравствуйте')->assertJsonPath('data.direction', 'incoming')->assertJsonPath('data.attachments', []);
        $this->postJson("/api/public/conversations/{$chat->id}/read", ['external_id' => $key])->assertOk();
        $this->assertSame('read', $chat->messages()->oldest('id')->value('status'));
    }

    public function test_reply_with_a_file_works(): void
    {
        Storage::fake('public');
        $chat = $this->chat('web_chat', $key = $this->key());

        $this->post("/api/public/conversations/{$chat->id}/reply", [
            'content' => 'Файлы', 'external_id' => $key, 'attachments' => [UploadedFile::fake()->create('foto.jpg', 20, 'image/jpeg')],
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.attachments.0.file_name', 'foto.jpg');
    }

    public function test_only_signed_in_customer_links_a_free_chat(): void
    {
        $key = $this->key();
        $chat = $this->chat('web_chat', $key);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/public/conversations/client?external_id={$key}")->assertOk();
        $this->assertNull($chat->fresh()->client_id);

        Sanctum::actingAs($first = $this->client());
        $this->getJson("/api/public/conversations/client?external_id={$key}")->assertOk();
        $this->assertSame($first->id, $chat->fresh()->client_id);

        Sanctum::actingAs($this->client());
        $this->getJson("/api/public/conversations/client?external_id={$key}")->assertOk();
        $this->assertSame($first->id, $chat->fresh()->client_id);
    }

    public function test_live_messages_go_to_an_open_channel_only_for_site_chats(): void
    {
        $chat = $this->chat('web_chat', $this->key());
        $names = fn (Conversation $c) => array_map(fn ($channel) => $channel->name, (new MessageCreated($c->messages()->first()))->broadcastOn());

        $this->assertSame(["private-conversation.{$chat->id}", $chat->publicChannelName()], $names($chat));
        $this->assertMatchesRegularExpression('/^public\.conversation\.[0-9a-f]{40}$/', $chat->publicChannelName());

        foreach (['telegram', 'email', 'vk', 'max', 'whatsapp'] as $source) {
            $other = $this->chat($source, $source.uniqid());
            $this->assertSame(["private-conversation.{$other->id}"], $names($other), $source);
        }
    }

    public function test_guest_cannot_start_a_chat_for_a_client(): void
    {
        $this->postJson('/api/conversations', ['client_id' => $this->client()->id, 'content' => 'взлом'])->assertUnauthorized();
    }
}
