<?php

namespace App\Services\Client;

use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Conversation;
use App\Models\MailSetting;
use App\Models\Message;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Подбор клиента для неизвестного чата: варианты по данным переписки и поиск по базе. */
class ClientCandidateFinder
{
    private const SUGGEST_LIMIT = 10;

    private const SEARCH_LIMIT = 30;

    /** Телефон магазина: встречается в цитатах писем, клиента по нему не ищем. */
    private const SHOP_PHONE = '79991178888';

    public function __construct(private ClientContactService $contacts) {}

    /** Варианты по id, номеру, email и ФИО из чата. Сначала самые точные совпадения. */
    public function suggest(Conversation $conversation): array
    {
        $reasons = [];
        $add = function (iterable $ids, string $reason) use (&$reasons) {
            foreach ($ids as $id) {
                $reasons[$id][] = $reason;
            }
        };

        [$type, $value] = $this->contacts->conversationContact($conversation);
        if (isset(ClientContact::MESSENGER_COLUMNS[$type])) {
            $owner = $this->contacts->findByMessenger($type, $value);
            $add($owner ? [$owner->id] : [], 'id мессенджера');
        } elseif ($type === ClientContact::PHONE) {
            $add($this->contacts->clientIdsByPhone($value), 'телефон');
        } elseif ($type === ClientContact::EMAIL) {
            $add($this->idsByEmail($value), 'email');
        }

        $messages = $conversation->messages()->reorder()->latest('id')
            ->where('direction', Message::DIRECTION_INCOMING)
            ->limit(200)->get(['content', 'source_data']);
        $text = $messages->pluck('content')->implode("\n");

        foreach ($this->phonesIn($text) as $phone) {
            $add($this->contacts->clientIdsByPhone($phone), 'телефон в переписке');
        }
        foreach ($this->emailsIn($text) as $email) {
            $add($this->idsByEmail($email), 'email в переписке');
        }

        $name = $conversation->contact_name
            ?: $messages->map(fn ($m) => $m->source_data['sender_name'] ?? null)->filter()->first();
        $words = $this->words((string) $name);
        // Одного имени мало: «Ирина» подойдёт сотням клиентов.
        if (count($words) >= 2) {
            $add($this->whereName(Client::query(), $words)->latest('id')->limit(self::SUGGEST_LIMIT)->pluck('id'), 'ФИО');
        }

        return $this->rows(array_slice(array_keys($reasons), 0, self::SUGGEST_LIMIT), $reasons);
    }

    /** Поиск по ФИО в любом порядке, телефону, email, id мессенджера, № клиента и № заказа. */
    public function search(string $search): array
    {
        $search = trim($search);
        $digits = preg_replace('/\D+/', '', $search);
        $query = Client::query();

        if (str_contains($search, '@')) {
            $query->where(fn (Builder $q) => $this->orWhereEmailLike($q, $search));
        } elseif ($digits !== '' && preg_match('/^[\d\s()+\-.№#]+$/u', $search)) {
            $orderClientIds = $this->idsByOrder((int) $digits);
            $query->where(function (Builder $q) use ($digits, $orderClientIds) {
                $q->whereKey($digits)
                    ->orWhereIn('id', $orderClientIds)
                    ->orWhereHas('profile', fn ($p) => $p->where('telegram_user_id', $digits)
                        ->orWhere('vk_user_id', $digits)
                        ->orWhere('max_user_id', $digits))
                    ->orWhereHas('contacts', fn ($c) => $c->where('normalized', $digits));

                if (strlen($digits) >= 4) {
                    // 8 912… и +7 912… — один номер, поэтому первую цифру полного номера не сравниваем.
                    $tail = strlen($digits) === 11 && in_array($digits[0], ['7', '8'], true) ? substr($digits, 1) : $digits;
                    $q->orWhereHas('profile', fn ($p) => $p->whereRaw("REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', '') LIKE ?", ["%{$tail}%"]))
                        ->orWhereHas('contacts', fn ($c) => $c->where('type', ClientContact::PHONE)->where('normalized', 'like', "%{$tail}%"));
                }
            });
        } else {
            $words = $this->words($search);
            if ($words === []) {
                return [];
            }
            $query->where(function (Builder $q) use ($words, $search) {
                $q->where(fn (Builder $name) => $this->whereName($name, $words));
                $this->orWhereEmailLike($q, $search);
            });
        }

        return $this->rows($query->latest('id')->limit(self::SEARCH_LIMIT)->pluck('id')->all());
    }

    private function orWhereEmailLike(Builder $query, string $email): void
    {
        $like = '%'.addcslashes($email, '%_\\').'%';
        $query->orWhere('email', 'like', $like)
            ->orWhereHas('contacts', fn ($c) => $c->where('type', ClientContact::EMAIL)->where('value', 'like', $like));
    }

    /** Каждое слово должно встретиться в фамилии, имени или отчестве. */
    private function whereName(Builder $query, array $words): Builder
    {
        return $query->whereHas('profile', function ($profile) use ($words) {
            foreach ($words as $word) {
                $like = addcslashes($word, '%_\\').'%';
                $profile->where(fn ($q) => $q->where('last_name', 'like', $like)
                    ->orWhere('first_name', 'like', $like)
                    ->orWhere('middle_name', 'like', $like));
            }
        });
    }

    /** @return array<int, string> */
    private function words(string $value): array
    {
        preg_match_all('/[\p{L}\-]{2,}/u', $value, $m);

        return array_slice($m[0], 0, 4);
    }

    /** @return array<int, int> */
    private function idsByEmail(string $email): array
    {
        $client = $this->contacts->findByEmail($email);

        return $client ? [$client->id] : [];
    }

    /** У гостевого заказа клиента нет: берём его по email из заказа. */
    private function idsByOrder(int $orderId): array
    {
        $order = Order::query()->find($orderId, ['id', 'client_id', 'email']);
        if (! $order) {
            return [];
        }

        return $order->client_id ? [$order->client_id] : (filled($order->email) ? $this->idsByEmail($order->email) : []);
    }

    /** @return array<int, string> */
    private function phonesIn(string $text): array
    {
        preg_match_all('/(?<!\d)(?:\+?7|8)[\s\-(]*\d{3}[\s\-)]*\d{3}[\s\-]*\d{2}[\s\-]*\d{2}(?!\d)/u', $text, $m);

        return Collection::make($m[0])
            ->map(fn ($phone) => ClientContact::normalize(ClientContact::PHONE, $phone))
            ->unique()->reject(fn ($phone) => $phone === self::SHOP_PHONE)->take(5)->values()->all();
    }

    /** @return array<int, string> */
    private function emailsIn(string $text): array
    {
        preg_match_all('/[\w.+\-]+@[\w\-]+(?:\.[\w\-]+)+/u', $text, $m);
        $own = mb_strtolower((string) MailSetting::query()->value('from_address'));
        $ownDomain = $own !== '' ? (string) strrchr($own, '@') : '';

        return Collection::make($m[0])
            ->map(fn ($email) => mb_strtolower($email))
            ->unique()->reject(fn ($email) => $ownDomain !== '' && str_ends_with($email, $ownDomain))->take(5)->values()->all();
    }

    private function rows(array $ids, array $reasons = []): array
    {
        $clients = Client::query()->whereKey($ids)
            ->with(['profile', 'lastOrder'])
            ->withCount('orders')
            ->get()->keyBy('id');

        return Collection::make($ids)->map(fn ($id) => $clients->get($id))->filter()->map(fn (Client $client) => [
            'id' => $client->id,
            'full_name' => $client->profile?->full_name ?: null,
            'phone' => $client->profile?->phone,
            'email' => $client->email,
            'orders_count' => $client->orders_count,
            'last_order' => $client->lastOrder ? [
                'id' => $client->lastOrder->id,
                'created_at' => $client->lastOrder->created_at?->toISOString(),
            ] : null,
            'matched_by' => array_values(array_unique($reasons[$client->id] ?? [])),
        ])->values()->all();
    }
}
