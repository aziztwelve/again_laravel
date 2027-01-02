<?php

namespace App\Http\Controllers\Api\Public\Conversation;

use App\Http\Controllers\Controller;
use App\Http\Requests\Conversation\SendMessageRequest;
use App\Models\Client;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\File\FileStorageService;
use App\Services\Messaging\ConversationService;
use Illuminate\Http\Request;

class PublicConversationController extends Controller
{
    protected $conversationService;
    protected $fileStorage;

    public function __construct(
        ConversationService $conversationService,
        FileStorageService  $fileStorage
    )
    {
        $this->conversationService = $conversationService;
        $this->fileStorage = $fileStorage;
    }

    /**
     * Получить или создать чат сайта для этого браузера.
     * GET /api/public/conversations/client?source=web_chat&external_id=...
     *
     * external_id — случайный код, который хранит браузер посетителя, он же ключ к чату. Отдаём только чаты
     * сайта и только по этому ключу: в остальных каналах external_id — это email, телефон или id мессенджера.
     */
    public function getOrCreateForClient(Request $request)
    {
        $data = $request->validate([
            'source' => 'nullable|in:web_chat',
            'external_id' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{16,64}$/'],
        ]);

        $conversation = Conversation::firstOrCreate(
            ['source' => 'web_chat', 'external_id' => $data['external_id']],
            ['status' => 'active', 'last_message_at' => now(), 'unread_messages_count' => 0],
        );

        // Клиент — только из его собственного входа: client_id из запроса может прислать кто угодно.
        $user = $request->user('sanctum');
        if ($user instanceof Client && ! $conversation->client_id) {
            $conversation->update(['client_id' => $user->id]);
        }

        $conversation->load('messages.attachments');

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $conversation->id,
                'source' => $conversation->source,
                'status' => $conversation->status,
                'channel' => $conversation->publicChannelName(),
                'messages' => $conversation->messages->map(fn (Message $message) => $this->messageData($message))->values(),
            ],
        ], 200);
    }

    /**
     * Отправить сообщение клиентом
     * POST /api/public/conversations/{conversation}/reply
     */
    public function reply(SendMessageRequest $request, Conversation $conversation)
    {
        $this->ensureOwnChat($request, $conversation);

        $validated = $request;

        $attachmentsData = [];

        try {
            // Обрабатываем файлы если они есть
            if ($request->hasFile('attachments')) {
                $attachmentsData = $this->fileStorage->storeAttachments(
                    $request->file('attachments')
                );
            }

            // Добавляем входящее сообщение (от клиента)
            $message = $this->conversationService->addMessage($conversation, [
                'direction' => Message::DIRECTION_INCOMING,
                'content' => $validated['content'],
                'attachments' => $attachmentsData,
                'status' => Message::STATUS_SENT,
            ]);

            // Обновляем время последнего сообщения и увеличиваем счётчик непрочитанных
            $conversation->update([
                'last_message_at' => now(),
                'unread_messages_count' => $conversation->messages()
                    ->where('direction', Message::DIRECTION_INCOMING)
                    ->where('status', '!=', Message::STATUS_READ)
                    ->count(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Message sent successfully.',
                'data' => $this->messageData($message->loadMissing('attachments')),
            ], 201);

        } catch (\Exception $e) {
            // При ошибке удаляем загруженные файлы
            if (!empty($attachmentsData)) {
                foreach ($attachmentsData as $attachment) {
                    $this->fileStorage->delete($attachment['file_path']);
                }
            }

            return response()->json([
                'success' => false,
                'message' => 'Failed to send message: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Отметить conversation как прочитанный
     * POST /api/public/conversations/{conversation}/read
     */
    public function read(Request $request, Conversation $conversation)
    {
        $this->ensureOwnChat($request, $conversation);

        // Обновляем статусы исходящих сообщений (от оператора) на прочитанные
        $conversation->messages()
            ->where('direction', Message::DIRECTION_OUTGOING)
            ->whereIn('status', [
                Message::STATUS_SENT,
                Message::STATUS_DELIVERED,
            ])
            ->update(['status' => Message::STATUS_READ]);

        // Сбрасываем счётчик непрочитанных входящих сообщений
        $conversation->update(['unread_messages_count' => 0]);

        return response()->json([
            'success' => true,
            'message' => 'Conversation marked as read.'
        ], 200);
    }

    /** Номер чата легко перебрать, поэтому писать и читать можно только с ключом этого чата. */
    private function ensureOwnChat(Request $request, Conversation $conversation): void
    {
        $key = $request->input('external_id');

        abort_unless(
            $conversation->source === 'web_chat'
                && is_string($key) && $key !== ''
                && hash_equals((string) $conversation->external_id, $key),
            404,
            'Чат не найден. Обновите страницу.'
        );
    }

    /** Только то, что показывает окно чата: без служебных данных (source_data, пути файлов). */
    private function messageData(Message $message): array
    {
        return [
            'id' => $message->id,
            'conversation_id' => $message->conversation_id,
            'direction' => $message->direction,
            'content' => $message->content,
            'content_type' => $message->content_type,
            'status' => $message->status,
            'created_at' => $message->created_at,
            'attachments' => $message->attachments
                ->map(fn ($file) => $file->only(['id', 'message_id', 'type', 'url', 'file_name', 'file_size', 'mime_type']))
                ->values(),
        ];
    }
}
