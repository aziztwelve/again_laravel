<?php

namespace App\Http\Controllers\Api\Admin;

use App\Helpers\PaginationHelper;
use App\Http\Controllers\Controller;
use App\Http\Resources\Client\ClientResource;
use App\Http\Resources\Conversation\ConversationResource;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Client\ClientContactService;
use App\Services\File\FileStorageService;
use App\Services\Messaging\ConversationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ConversationController extends Controller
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

    // Список чатов (пагинация)
    public function index(Request $request)
    {
        // Опциональный параметр фильтрации
        $validated = $request->validate([
            'per_page' => 'nullable|integer|min:1',
            'source' => 'nullable|in:telegram,whatsapp,web_chat,vk,email,max',
            'search' => 'nullable|string|max:255',
        ]);

        // Базовый запрос с нужными связями
        $query = Conversation::with([
            'lastMessage',
            'client.profile',
            'client.lastOrder',
            'assignedUser',

        ])
            ->whereHas('messages')
            ->orderBy('last_message_at', 'desc');

        // Если пришёл source — добавляем where-условие
        if (!empty($validated['source'])) {
            $query->where('source', $validated['source']);
        }



        // Число в поиске прежде всего означает номер чата. Раньше поиск по
        // содержимому сообщения тоже находил, например, «204», а сортировка
        // по дате ставила его выше точного чата «278».
        $search = trim((string) ($validated['search'] ?? ''));
        if ($search !== '' && ctype_digit($search) && Conversation::whereKey($search)->exists()) {
            $query->whereKey($search);
        // Поиск по клиенту (имя, email, телефон) и тексту последнего сообщения.
        } elseif ($search !== '') {

            $query->where(function ($q) use ($search) {
                // Поиск по клиенту
                $q->orWhereHas('client', function ($clientQuery) use ($search) {
                    // По email клиента
                    $clientQuery->where('email', 'like', "%{$search}%")
                        // По профилю клиента (имя, фамилия, телефон)
                        ->orWhereHas('profile', function ($profileQuery) use ($search) {
                            $profileQuery->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%")
                                ->orWhere('phone', 'like', "%{$search}%")
                                ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%{$search}%"]);
                        })
                        ->orWhereHas('contacts', fn ($contactQuery) => $contactQuery->where('value', 'like', "%{$search}%"));
                });

                // Имя и телефон собеседника из мессенджера (если клиент не привязан)
                $q->orWhere('contact_name', 'like', "%{$search}%")
                    ->orWhere('contact_phone', 'like', "%{$search}%");

                // Поиск по тексту последнего сообщения
                $q->orWhereHas('lastMessage', function ($messageQuery) use ($search) {
                    $messageQuery->where('content', 'like', "%{$search}%");
                });
            });
        }

        // Пагинация
        $perPage = $validated['per_page'] ?? 20;
        $conversations = $query->paginate($perPage);



        return response()->json([
            'data' => $conversations->items(),
            'meta' => PaginationHelper::format($conversations)
        ]);
    }

    /**
     * Все диалоги конкретного клиента — для inline-чата на странице заказа.
     *
     * Ищет диалоги двумя способами:
     *   1) По прямой привязке `conversations.client_id`.
     *   2) «Анонимные» диалоги без client_id, у которых external_id источника
     *      совпадает с email клиента (source=email) или с его телефоном
     *      (source=whatsapp / vk / telegram / max — там external_id обычно
     *      хранит номер или username). Такие диалоги автоматически
     *      привязываются к клиенту (UPDATE client_id), чтобы в следующий
     *      раз не нужно было их искать.
     */
    public function byClient(Client $client)
    {
        $client->loadMissing(['profile', 'contacts']);

        // 1) Прямая привязка
        $direct = Conversation::query()
            ->where('client_id', $client->id)
            ->get(['id']);

        // 2) Подбор анонимных диалогов по контактам клиента.
        $emails = $client->contacts->where('type', ClientContact::EMAIL)->pluck('normalized')
            ->push(ClientContact::normalize(ClientContact::EMAIL, $client->email))
            ->filter()->unique()->values()->all();
        // Сравниваем по «хвосту» цифр — 10 последних разрядов российского номера.
        $phoneTails = $client->contacts->where('type', ClientContact::PHONE)->pluck('normalized')
            ->push(ClientContact::normalize(ClientContact::PHONE, $client->profile?->phone))
            ->map(fn ($digits) => substr($digits, -10))
            ->filter()->unique()->values()->all();

        $matched = collect();
        $externalIds = $this->profileExternalIds($client);
        if ($emails || $phoneTails || $externalIds) {
            $matched = Conversation::query()
                ->whereNull('client_id')
                ->where(function ($q) use ($emails, $phoneTails, $externalIds) {
                    if ($emails) {
                        $q->orWhere(function ($qq) use ($emails) {
                            $qq->where('source', 'email')
                                ->whereIn(DB::raw('LOWER(external_id)'), $emails);
                        });
                    }

                    foreach ($externalIds as $source => $ids) {
                        $q->orWhere(function ($qq) use ($source, $ids) {
                            $qq->where('source', $source)
                                ->whereIn('external_id', $ids);
                        });
                    }

                    // Для WhatsApp external_id обычно содержит номер
                    // ('79991234567@c.us'). Telegram/VK/MAX матчим по *_user_id выше.
                    foreach ($phoneTails as $tail) {
                        $q->orWhere(function ($qq) use ($tail) {
                            $qq->where('source', 'whatsapp')
                                ->where('external_id', 'like', "%{$tail}%");
                        });
                    }
                })
                ->get(['id']);
        }

        // Автоматически привязываем найденные «анонимные» диалоги к клиенту,
        // чтобы дальнейшая логика (например, /conversations) их видела.
        if ($matched->isNotEmpty()) {
            Conversation::query()
                ->whereIn('id', $matched->pluck('id'))
                ->update(['client_id' => $client->id]);
        }

        $ids = $direct->pluck('id')->merge($matched->pluck('id'))->unique();

        $conversations = Conversation::query()
            ->whereIn('id', $ids)
            ->with([
                'lastMessage',
                'client.profile',
                'assignedUser',
            ])
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $conversations,
        ]);
    }

    /**
     * Все диалоги по заказу. Для обычного заказа используем клиента; для
     * гостевого — email/телефон из самого заказа и адреса доставки.
     */
    public function byOrder(Order $order)
    {
        $order->loadMissing(['client.profile', 'address']);

        // Точная привязка через deeplink: сообщения несут order_id в JSON.
        // Не теряем эти диалоги, если у заказа уже появился client_id (для
        // гостевого чекаута клиент часто создаётся уже после первого сообщения).
        $boundConversationIds = Message::query()
            ->where('source_data->order_id', $order->id)
            ->distinct()
            ->pluck('conversation_id');

        if ($order->client) {
            $conversationIds = Conversation::query()
                ->where('client_id', $order->client_id)
                ->pluck('id')
                ->merge($boundConversationIds)
                ->unique();

            $conversations = Conversation::query()
                ->whereIn('id', $conversationIds)
                ->with([
                    'lastMessage',
                    'client.profile',
                    'assignedUser',
                ])
                ->orderByDesc('last_message_at')
                ->orderByDesc('id')
                ->get();

            return response()->json(['data' => $conversations]);
        }

        $email = $order->email ? mb_strtolower(trim($order->email)) : null;
        $phoneDigits = $order->address?->recipient_phone
            ? preg_replace('/\D+/', '', $order->address->recipient_phone)
            : null;

        if ($phoneDigits === '') {
            $phoneDigits = null;
        }

        $conversations = Conversation::query()
            ->where(function ($query) use ($boundConversationIds, $email, $phoneDigits) {
                $query->whereIn('id', $boundConversationIds)
                    ->orWhere(function ($q) use ($email, $phoneDigits) {
                        $q->whereNull('client_id')
                            ->where(function ($contactQuery) use ($email, $phoneDigits) {
                                if ($email) {
                                    $contactQuery->orWhere(function ($qq) use ($email) {
                                        $qq->where('source', 'email')
                                            ->whereRaw('LOWER(external_id) = ?', [$email]);
                                    });
                                }

                                if ($phoneDigits) {
                                    $tail = substr($phoneDigits, -10);
                                    if (strlen($tail) >= 7) {
                                        $contactQuery->orWhere(function ($qq) use ($tail) {
                                            $qq->where('source', 'whatsapp')
                                                ->where('external_id', 'like', "%{$tail}%");
                                        });
                                    }
                                }
                            });
                    });
            })
            ->with([
                'lastMessage',
                'client.profile',
                'assignedUser',
            ])
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $conversations,
        ]);
    }

    /** Основные и дополнительные id мессенджеров: ['telegram' => [...], …]. */
    private function profileExternalIds(Client $client): array
    {
        $ids = [];
        foreach (ClientContact::MESSENGER_COLUMNS as $source => $column) {
            $ids[$source] = $client->contacts->where('type', $source)->pluck('value')
                ->push($client->profile?->{$column})
                ->when($source === ClientContact::TELEGRAM, fn ($list) => $list->push($client->profile?->telegram_chat_id))
                ->filter()->map(fn ($id) => (string) $id)->unique()->values()->all();
        }

        return array_filter($ids);
    }

    // Получение конкретного чата + сообщений и связей
    public function show(Conversation $conversation)
    {
        $conversation->load([
            'messages.attachments',
            'client.profile',
            'client.segments',
            'client.lastOrder',
            'client.tags',
            'assignedUser',
            'participants.user'
        ]);

        // Отмечаем как прочитанные только сообщения от клиента
        $this->conversationService->markAsRead($conversation);

        return ConversationResource::make($conversation);
    }

    public function markAsRead(Conversation $conversation)
    {
        $this->conversationService->markAsRead($conversation);
        return ConversationResource::make($conversation->fresh());
    }

    public function markAsUnread(Conversation $conversation)
    {
        $this->conversationService->markAsUnread($conversation);
        return ConversationResource::make($conversation->fresh());
    }

    /**
     * Привязывает сохранённого клиента к анонимному диалогу и запоминает контакт,
     * с которого он написал (телефон, email или id мессенджера).
     */
    public function attachClient(Request $request, Conversation $conversation)
    {
        // Привязка записывает мессенджер в профиль, и туда идут уведомления по заказам:
        // токену покупателя, который проходит auth:sanctum, она недоступна.
        abort_unless($request->user() instanceof User, 403, 'Доступ запрещён');

        if ($conversation->client_id !== null) {
            return response()->json([
                'message' => 'Клиент уже привязан к этому диалогу.',
            ], 422);
        }

        $validated = $request->validate([
            'client_id' => 'required|integer|exists:clients,id',
        ]);

        $note = app(ClientContactService::class)->linkConversation($conversation, (int) $validated['client_id']);

        $conversation->load([
            'client.profile',
            'client.lastOrder',
            'client.segments',
            'client.tags',
        ]);

        return response()->json([
            'message' => 'Клиент привязан к диалогу.',
            'note' => $note,
            'client' => new ClientResource($conversation->client),
        ]);
    }

    /**
     * Создаёт клиента из анонимного диалога и сразу привязывает его.
     * Email и телефон проверяются до создания, чтобы не плодить дубликаты.
     */
    public function createAndAttachClient(Request $request, Conversation $conversation)
    {
        // Привязка записывает мессенджер в профиль, и туда идут уведомления по заказам:
        // токену покупателя, который проходит auth:sanctum, она недоступна.
        abort_unless($request->user() instanceof User, 403, 'Доступ запрещён');

        if ($conversation->client_id !== null) {
            return response()->json([
                'message' => 'Клиент уже привязан к этому диалогу.',
            ], 422);
        }

        $validated = $request->validate([
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'middle_name' => 'nullable|string|max:255',
            'phone' => 'required|string|max:255',
            'email' => 'required|string|email|max:255',
        ]);

        $email = mb_strtolower(trim($validated['email']));
        $phone = trim($validated['phone']);
        $phoneDigits = preg_replace('/\D+/', '', $phone);
        $phoneTail = strlen($phoneDigits) >= 10 ? substr($phoneDigits, -10) : $phoneDigits;

        $emailExists = Client::query()
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereRaw('LOWER(email) = ?', [$email])
                ->orWhereHas('contacts', fn ($c) => $c->where('type', ClientContact::EMAIL)->where('normalized', $email)))
            ->exists();
        $phoneExists = app(ClientContactService::class)->clientIdsByPhone($phone) !== [] || $phoneTail !== '' && UserProfile::query()
            ->whereRaw("RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone, ''), '+', ''), ' ', ''), '(', ''), ')', ''), '-', ''), '.', ''), 10) = ?", [$phoneTail])
            ->exists();

        if ($emailExists || $phoneExists) {
            $message = $emailExists && $phoneExists
                ? 'Клиент с таким email и номером телефона уже существует.'
                : ($emailExists
                    ? 'Клиент с таким email уже существует.'
                    : 'Клиент с таким номером телефона уже существует.');

            return response()->json(['message' => $message], 422);
        }

        $client = DB::transaction(function () use ($conversation, $validated, $email, $phone) {
            $lockedConversation = Conversation::query()
                ->lockForUpdate()
                ->findOrFail($conversation->id);

            if ($lockedConversation->client_id !== null) {
                abort(422, 'Клиент уже привязан к этому диалогу.');
            }

            $client = Client::create(['email' => $email]);
            $client->profile()->create([
                'first_name' => trim($validated['first_name']),
                'last_name' => trim($validated['last_name']),
                'middle_name' => filled($validated['middle_name'] ?? null) ? trim($validated['middle_name']) : null,
                'phone' => $phone,
            ]);

            app(ClientContactService::class)->linkConversation($lockedConversation, $client->id);

            return $client->load(['profile', 'lastOrder', 'segments', 'tags']);
        });

        return response()->json([
            'message' => 'Данные клиента сохранены.',
            'client' => new ClientResource($client),
        ], 201);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'client_id' => 'required|exists:clients,id',
            'source' => 'nullable|string',
            'external_id' => 'nullable|string',
            'content' => 'required|string',
            'attachments' => 'nullable|array|max:5',
            'attachments.*' => 'file|mimes:jpg,jpeg,png,mp3,wav,ogg,m4a,mp4|max:10240',
        ]);

        $attachmentsData = [];

        try {
            // Обрабатываем файлы если они есть
            if ($request->hasFile('attachments')) {
                $attachmentsData = $this->fileStorage->storeAttachments(
                    $request->file('attachments')
                );
            }

            // 1) создаём сам разговор
            $conversation = $this->conversationService->createConversation(
                $validated['source'] ?? 'web_chat',
                $validated['external_id'] ?? '',
                $validated['client_id']
            );

            // 2) сразу добавляем первое сообщение
            $message = $this->conversationService->addMessage($conversation, [
                'direction' => 'incoming',
                'content' => $validated['content'],
                'attachments' => $attachmentsData,
            ]);

            // 3) вернуть разговор с вложениями сообщений
            $conversation->load('messages.attachments');

            return response()->json([
                'message' => 'Conversation started successfully.',
                'conversation' => $conversation,
                'firstMessage' => $message,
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
                'message' => 'Failed to create conversation: ' . $e->getMessage()
            ], 500);
        }
    }


    // Ответить на сообщение
    public function reply(Request $request, Conversation $conversation)
    {

        $validated = $request->validate([
            'content' => 'nullable|string',
            'attachments' => 'nullable|array|max:5',
            'attachments.*' => 'file|mimes:jpg,jpeg,png,mp3,wav,ogg,m4a,mp4|max:10240',
        ]);

        // Канал недоступен (например, WhatsApp отключён): ничего не сохраняем и не грузим файлы.
        if ($reason = $this->conversationService->outgoingBlockReason($conversation)) {
            return response()->json(['success' => false, 'message' => $reason], 409);
        }

        $attachmentsData = [];

        try {
            // Обрабатываем файлы если они есть
            if ($request->hasFile('attachments')) {
                $attachmentsData = $this->fileStorage->storeAttachments(
                    $request->file('attachments')
                );
            }

            // 1) Добавляем исходящее сообщение
            $message = $this->conversationService->addMessage($conversation, [
                'direction' => Message::DIRECTION_OUTGOING,
                'content' => $validated['content'],
                'attachments' => $attachmentsData,
                'status' => Message::STATUS_SENT,
            ]);

            // 2) Обновляем время последнего сообщения
            $conversation->update([
                'last_message_at' => now(),
                // 3) Сбрасываем счётчик непрочитанных входящих
                'unread_messages_count' => 0,
            ]);

            // Канал принял запрос, но отправка не удалась: сообщение сохранено со статусом
            // «не отправлено», а оператор получает явную ошибку.
            if ($message->status === Message::STATUS_FAILED) {
                return response()->json([
                    'success' => false,
                    'message' => 'Сообщение не отправлено: канал связи отказал. Проверьте подключение мессенджера и повторите.',
                    'data' => $message,
                ], 502);
            }

            return response()->json([
                'message' => 'Reply sent successfully.',
                'data' => $message,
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
                'message' => 'Failed to send reply: ' . $e->getMessage()
            ], 500);
        }
    }

    public function incomingForClient(Request $request)
    {
        $validated = $request->validate([
            'client_id' => 'nullable|exists:clients,id',
            'external_id' => 'nullable|string',
            'source' => 'nullable|in:telegram,whatsapp,web_chat,email,vk,max',
            'content' => 'required|string',
            'attachments' => 'nullable|array|max:5',
            'attachments.*' => 'file|mimes:jpg,jpeg,png,mp3,wav,ogg,m4a,mp4|max:10240',
        ]);

        // Ищем разговор
        $conversation = Conversation::query()
            ->when($validated['client_id'] ?? null, function ($q, $clientId) {
                $q->where('client_id', $clientId);
            })
            ->when($validated['external_id'] ?? null, function ($q, $externalId) use ($validated) {
                $q->where('external_id', $externalId)
                    ->when($validated['source'] ?? null, fn($qq) => $qq->where('source', $validated['source']));
            })
            ->first();

        if (!$conversation) {
            return response()->json([
                'error' => 'Диалог не найден'
            ], 404);
        }

        $attachmentsData = [];

        try {
            // Обрабатываем файлы если они есть
            if ($request->hasFile('attachments')) {
                $attachmentsData = $this->fileStorage->storeAttachments(
                    $request->file('attachments')
                );
            }

            // Добавляем сообщение через сервис
            $message = $this->conversationService->addMessage($conversation, [
                'direction' => Message::DIRECTION_INCOMING,
                'content' => $validated['content'],
                'attachments' => $attachmentsData,
                'status' => Message::STATUS_SENT,
            ]);

            return response()->json([
                'message' => 'Входящее сообщение сохранено.',
                'data' => $message,
                'unread_count' => $conversation->unread_messages_count,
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
                'message' => 'Failed to save message: ' . $e->getMessage()
            ], 500);
        }
    }

    public function incoming(Request $request, Conversation $conversation)
    {
        $validated = $request->validate([
            'content' => 'required|string',
            'attachments' => 'nullable|array|max:5',
            'attachments.*' => 'file|mimes:jpg,jpeg,png,mp3,wav,ogg,m4a,mp4|max:10240',
        ]);

        $attachmentsData = [];

        try {
            // Обрабатываем файлы если они есть
            if ($request->hasFile('attachments')) {
                $attachmentsData = $this->fileStorage->storeAttachments(
                    $request->file('attachments')
                );
            }

            $message = $this->conversationService->addMessage($conversation, [
                'direction' => Message::DIRECTION_INCOMING,
                'content' => $validated['content'],
                'attachments' => $attachmentsData,
                'status' => Message::STATUS_SENT,
            ]);

            return response()->json([
                'message' => 'Incoming message saved.',
                'data' => $message,
                'unread_count' => $conversation->unread_messages_count,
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
                'message' => 'Failed to save incoming message: ' . $e->getMessage()
            ], 500);
        }
    }

    // Закрыть чат
    public function close(Conversation $conversation)
    {
        $this->conversationService->closeConversation($conversation);

        return response()->json([
            'message' => 'Conversation closed.'
        ], 200);
    }

    // Назначить оператора (менеджера)
    public function assign(Request $request, Conversation $conversation)
    {
        $validated = $request->validate([
            'user_id' => 'required|exists:users,id'
        ]);

        $user = User::findOrFail($validated['user_id']);

        $this->conversationService->assignManager($conversation, $user);

        return response()->json([
            'message' => 'Conversation assigned to user.',
            'assigned_user' => $user
        ], 200);
    }
}
