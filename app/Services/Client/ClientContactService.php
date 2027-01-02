<?php

namespace App\Services\Client;

use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Conversation;
use App\Models\UserProfile;
use Illuminate\Support\Facades\DB;

/**
 * Контакты клиента: привязка чата вместе с его номером, email или id мессенджера,
 * выбор основного контакта и поиск клиента по дополнительному контакту.
 */
class ClientContactService
{
    private const MESSENGER_NAMES = [
        ClientContact::TELEGRAM => 'Telegram',
        ClientContact::VK => 'ВКонтакте',
        ClientContact::MAX => 'MAX',
    ];

    /**
     * Привязать неизвестный чат к клиенту и запомнить контакт, с которого написали.
     *
     * @return string|null пояснение для менеджера, если контакт сохранить не удалось
     */
    public function linkConversation(Conversation $conversation, int $clientId): ?string
    {
        return DB::transaction(function () use ($conversation, $clientId) {
            $locked = Conversation::query()->lockForUpdate()->findOrFail($conversation->id);
            if ($locked->client_id !== null) {
                abort(422, 'Клиент уже привязан к этому диалогу.');
            }

            $client = Client::query()->lockForUpdate()->find($clientId);
            if (! $client) {
                abort(422, 'Клиент не найден или удалён.');
            }

            $note = null;
            [$type, $value] = $this->conversationContact($locked);
            if ($type !== null) {
                $note = $this->addContact($client, $type, $value);
            }

            $locked->update(['client_id' => $client->id]);
            $conversation->setRawAttributes($locked->getAttributes(), true);

            return $note;
        });
    }

    /**
     * Контакт собеседника: [тип, значение] или [null, null].
     * У WhatsApp внешний id часто вида …@lid — это не номер, номер приходит отдельно.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function conversationContact(Conversation $conversation): array
    {
        $externalId = trim((string) $conversation->external_id);

        if ($conversation->source === 'whatsapp') {
            $phone = $conversation->contact_phone;
            if (blank($phone) && preg_match('/^\+?(\d{7,15})(@c\.us)?$/', $externalId, $m)) {
                $phone = $m[1];
            }

            return filled($phone) ? [ClientContact::PHONE, '+'.ltrim((string) $phone, '+')] : [null, null];
        }

        if ($externalId !== '' && ($conversation->source === ClientContact::EMAIL || isset(ClientContact::MESSENGER_COLUMNS[$conversation->source]))) {
            return [$conversation->source, $externalId];
        }

        return [null, null];
    }

    /** Добавить контакт: пустое место занимает как основной, иначе становится дополнительным. */
    private function addContact(Client $client, string $type, string $value): ?string
    {
        $normalized = ClientContact::normalize($type, $value);
        if ($normalized === '') {
            return null;
        }

        // Один номер бывает у нескольких клиентов (семья), email и id мессенджера — только у одного.
        if ($type !== ClientContact::PHONE && ($owner = $this->otherOwner($client, $type, $normalized))) {
            $name = $owner->profile?->full_name;
            $ownerLabel = '№ '.$owner->id.($name ? " ({$name})" : '');

            if ($type === ClientContact::EMAIL) {
                return "Email {$value} не добавлен: он уже записан у клиента {$ownerLabel}.";
            }

            abort(422, 'Этот '.self::MESSENGER_NAMES[$type]." уже записан у клиента {$ownerLabel}. Привяжите чат к нему.");
        }

        $current = $this->mainValue($client, $type);
        if (ClientContact::normalize($type, $current) === $normalized) {
            return null;
        }

        if (ClientContact::normalize($type, $current) === '') {
            $this->setMainValue($client, $type, $value);

            return null;
        }

        $client->contacts()->firstOrCreate(['type' => $type, 'normalized' => $normalized], ['value' => $value]);

        return null;
    }

    /**
     * Сделать контакт основным. $contactId = null — вернуть письма на email для входа.
     * Телефон и id мессенджеров меняются местами; email для входа остаётся прежним.
     */
    public function makePrimary(Client $client, string $type, ?int $contactId): void
    {
        DB::transaction(function () use ($client, $type, $contactId) {
            Client::query()->lockForUpdate()->findOrFail($client->id);

            if ($type === ClientContact::EMAIL) {
                $contact = $contactId ? $client->contacts()->where('type', $type)->findOrFail($contactId) : null;
                $client->contacts()->where('type', $type)->update(['is_primary' => false]);
                $contact?->update(['is_primary' => true]);

                return;
            }

            $contact = $client->contacts()->where('type', $type)->findOrFail((int) $contactId);
            $previous = $this->mainValue($client, $type);
            $previousNormalized = ClientContact::normalize($type, $previous);
            $newValue = $contact->value;
            $contact->delete();

            if ($previousNormalized !== '') {
                $client->contacts()->firstOrCreate(
                    ['type' => $type, 'normalized' => $previousNormalized],
                    ['value' => $previous],
                );
            }
            $this->setMainValue($client, $type, $newValue);
        });
        $client->unsetRelation('contacts');
    }

    /**
     * Все контакты клиента для панели «О клиенте».
     *
     * @return array<int, array{id: ?int, type: string, value: string, is_primary: bool, is_login: bool}>
     */
    public function listFor(Client $client): array
    {
        $client->load(['profile', 'contacts']);
        $rows = [];

        foreach ([ClientContact::PHONE, ClientContact::EMAIL, ...array_keys(ClientContact::MESSENGER_COLUMNS)] as $type) {
            $extra = $client->contacts->where('type', $type);
            $main = $this->mainValue($client, $type);
            if (ClientContact::normalize($type, $main) !== '') {
                $rows[] = [
                    'id' => null, 'type' => $type, 'value' => (string) $main,
                    'is_primary' => ! $extra->contains('is_primary', true),
                    'is_login' => $type === ClientContact::EMAIL,
                ];
            }
            foreach ($extra as $contact) {
                $rows[] = [
                    'id' => $contact->id, 'type' => $type, 'value' => $contact->value,
                    'is_primary' => $contact->is_primary, 'is_login' => false,
                ];
            }
        }

        // В WhatsApp уведомления не отправляем, поэтому основного нет: просто показываем привязанные чаты.
        $chats = Conversation::query()->where('client_id', $client->id)->where('source', 'whatsapp')->orderBy('id')->get();
        foreach ($chats as $chat) {
            [, $phone] = $this->conversationContact($chat);
            $rows[] = [
                'id' => null, 'type' => 'whatsapp', 'value' => $phone ?? ($chat->contact_name ?: 'номер скрыт'),
                'is_primary' => false, 'is_login' => false,
            ];
        }

        return $rows;
    }

    /** Клиент по id мессенджера: сначала основной id, затем дополнительный. */
    public function findByMessenger(string $type, string $externalId): ?Client
    {
        return Client::query()
            ->whereHas('profile', fn ($q) => $q->where(ClientContact::MESSENGER_COLUMNS[$type], $externalId))
            ->first() ?? $this->findByExtra($type, $externalId);
    }

    public function findByEmail(string $email): ?Client
    {
        return Client::query()->where('email', $email)->first() ?? $this->findByExtra(ClientContact::EMAIL, $email);
    }

    /**
     * Клиенты с таким телефоном, основным или дополнительным.
     *
     * @return array<int, int>
     */
    public function clientIdsByPhone(string $phone): array
    {
        $normalized = ClientContact::normalize(ClientContact::PHONE, $phone);
        if (strlen($normalized) < 10) {
            return [];
        }

        $ids = UserProfile::query()
            ->whereNotNull('client_id')
            ->whereRaw("RIGHT(REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', ''), 10) = ?", [substr($normalized, -10)])
            ->pluck('client_id')
            ->merge(ClientContact::query()->where('type', ClientContact::PHONE)->where('normalized', $normalized)->pluck('client_id'))
            ->unique();

        return Client::query()->whereKey($ids)->pluck('id')->all();
    }

    private function findByExtra(string $type, string $value): ?Client
    {
        $normalized = ClientContact::normalize($type, $value);

        return $normalized === '' ? null : Client::query()
            ->whereHas('contacts', fn ($q) => $q->where('type', $type)->where('normalized', $normalized))
            ->first();
    }

    private function otherOwner(Client $client, string $type, string $normalized): ?Client
    {
        $owned = function ($q) use ($type, $normalized) {
            $q->whereHas('contacts', fn ($c) => $c->where('type', $type)->where('normalized', $normalized));
            if ($type === ClientContact::EMAIL) {
                $q->orWhere('email', $normalized);
            } else {
                $q->orWhereHas('profile', fn ($p) => $p->where(ClientContact::MESSENGER_COLUMNS[$type], $normalized));
            }
        };

        $owner = Client::query()->with('profile')->whereKeyNot($client->id)->where($owned)->first();

        // У удалённого клиента id мессенджера освобождаем: vk_user_id уникален на всю таблицу.
        if (! $owner && $type !== ClientContact::EMAIL) {
            $column = ClientContact::MESSENGER_COLUMNS[$type];
            UserProfile::query()
                ->where($column, $normalized)
                ->whereIn('client_id', Client::onlyTrashed()->select('id'))
                ->update([$column => null] + ($type === ClientContact::TELEGRAM ? ['telegram_chat_id' => null] : []));
        }

        return $owner;
    }

    private function mainValue(Client $client, string $type): ?string
    {
        $value = match ($type) {
            ClientContact::EMAIL => $client->email,
            ClientContact::PHONE => $client->profile?->phone,
            default => $client->profile?->{ClientContact::MESSENGER_COLUMNS[$type]},
        };

        return $value === null ? null : (string) $value;
    }

    private function setMainValue(Client $client, string $type, string $value): void
    {
        if ($type === ClientContact::EMAIL) {
            $client->update(['email' => $value]);

            return;
        }

        $data = [$type === ClientContact::PHONE ? 'phone' : ClientContact::MESSENGER_COLUMNS[$type] => $value];
        if ($type === ClientContact::TELEGRAM) {
            // Уведомления берут chat_id раньше user_id: старый увёл бы их на прежний аккаунт.
            $data['telegram_chat_id'] = null;
        }
        $client->profile()->updateOrCreate(['client_id' => $client->id], $data);
        $client->unsetRelation('profile');
    }
}
