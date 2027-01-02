<?php

namespace App\Services\RedEnvelope;

use App\Enums\OrderStatus;
use App\Models\Client;
use App\Models\Order;
use App\Models\RedEnvelope;
use App\Models\RedEnvelopeGift;
use App\Models\RedEnvelopeIssue;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Выдача подарка акции «Красный конверт» за оплаченный заказ. См. docs/tasks/red-envelope.md.
 *
 * Подарок — общий промокод конверта (например КРАСНЫЙ500): клиента привязывают к нему в promo_code_client,
 * как у промокода на день рождения. Выбор взвешенный (вес = доля выпадения), с необязательным потолком выдач.
 */
class RedEnvelopeIssueService
{
    /** Название товара «Подарочный сертификат»: в сумму порога не входит. */
    public const GIFT_CARD_PRODUCT_NAME = 'Подарочный сертификат';

    /** @var Closure(int, int): int */
    private Closure $random;

    /** @param  (callable(int, int): int)|null  $random  источник случайных чисел (в тестах подменяется) */
    public function __construct(?callable $random = null)
    {
        $this->random = $random !== null
            ? Closure::fromCallable($random)
            : fn (int $min, int $max): int => random_int($min, $max);
    }

    /**
     * Сумма заказа для порога конверта: товары после всех скидок и промокода, без доставки,
     * без подарочных позиций акций и без позиций «Подарочный сертификат».
     * Оплата подарочной картой её не уменьшает.
     */
    public function qualifyingAmount(Order $order): float
    {
        $order->loadMissing('items.product');

        $total = 0.0;
        foreach ($order->items as $item) {
            if ($item->is_gift || $item->product?->name === self::GIFT_CARD_PRODUCT_NAME) {
                continue;
            }
            $total += (float) $item->price * (int) $item->quantity;
        }

        return round($total, 2);
    }

    /** Конверт, под который подходит заказ: из подходящих берётся с наибольшим порогом. */
    public function envelopeFor(Order $order): ?RedEnvelope
    {
        $amount = $this->qualifyingAmount($order);

        return RedEnvelope::query()
            ->where('is_active', true)
            ->orderByDesc('min_order_amount')
            ->orderByDesc('id')
            ->get()
            ->first(fn (RedEnvelope $envelope) => $amount >= (float) $envelope->min_order_amount
                && $envelope->coversOrder($order));
    }

    public function orderIsEligible(Order $order): bool
    {
        if (! $order->isPaid() || $order->client_id === null) {
            return false;
        }

        return ! in_array($order->status, [
            OrderStatus::CANCELLED,
            OrderStatus::RETURN_PAYMENT,
            OrderStatus::PRODUCT_RETURN,
        ], true);
    }

    /**
     * Записать заказ в акцию и выдать подарок. Повторный вызов по тому же заказу ничего не меняет
     * (уникальный индекс журнала): событие оплаты может прийти несколько раз.
     *
     * @return RedEnvelopeIssue|null null — заказ под акцию не подходит; wasRecentlyCreated — запись создана этим вызовом
     */
    public function issueForOrder(Order $order): ?RedEnvelopeIssue
    {
        $order = Order::query()->with(['items.product', 'client.profile', 'address'])->find($order->id);
        if (! $order || ! $this->orderIsEligible($order)) {
            return null;
        }

        $envelope = $this->envelopeFor($order);
        if (! $envelope) {
            return null;
        }

        try {
            return DB::transaction(fn () => $this->issueInTransaction($order, $envelope->id));
        } catch (QueryException $exception) {
            // Два одновременных вызова по одному заказу: второй упёрся в уникальный индекс журнала.
            $existing = RedEnvelopeIssue::query()
                ->where('red_envelope_id', $envelope->id)
                ->where('order_id', $order->id)
                ->first();
            if ($existing) {
                return $existing;
            }

            throw $exception;
        }
    }

    private function issueInTransaction(Order $order, int $envelopeId): RedEnvelopeIssue
    {
        // Блокировка конверта выстраивает выдачи в очередь: потолок и вес считаются без гонок.
        RedEnvelope::query()->whereKey($envelopeId)->lockForUpdate()->first();

        $existing = RedEnvelopeIssue::query()
            ->where('red_envelope_id', $envelopeId)
            ->where('order_id', $order->id)
            ->first();
        if ($existing) {
            return $existing;
        }

        $gifts = RedEnvelopeGift::query()
            ->where('red_envelope_id', $envelopeId)
            ->with('promoCode')
            ->orderBy('id')
            ->get()
            ->filter(fn (RedEnvelopeGift $gift) => $this->isDrawable($gift));

        $email = trim((string) ($order->email ?: $order->client?->notificationEmail()));

        if ($gifts->isEmpty()) {
            Log::warning('Красный конверт: подарки исчерпаны, заказ участвует без подарка', [
                'red_envelope_id' => $envelopeId,
                'order_id' => $order->id,
            ]);

            return RedEnvelopeIssue::create([
                'red_envelope_id' => $envelopeId,
                'order_id' => $order->id,
                'client_id' => $order->client_id,
                'status' => RedEnvelopeIssue::STATUS_NO_GIFT,
                'email' => $email !== '' ? $email : null,
                'note' => 'Подарки конверта исчерпаны',
            ]);
        }

        $gift = $this->pickGift($gifts);
        $gift->increment('drops_count');

        $notes = [];
        $linkedIds = [];
        $client = $order->client;
        if ($client) {
            if ($this->linkClient($client, $gift->promo_code_id)) {
                $linkedIds[] = $client->id;
            } else {
                $notes[] = 'Этот код уже был у клиента';
            }
        }
        // Покупатель, найденный по телефону, мог войти в ЛК под другой почтой: привязываем и клиента с почтой заказа.
        if ($email !== '') {
            $byEmail = Client::query()->where('email', $email)->where('id', '!=', $order->client_id)->first();
            if ($byEmail && $this->linkClient($byEmail, $gift->promo_code_id)) {
                $linkedIds[] = $byEmail->id;
            }
        }
        if ($email === '') {
            $notes[] = 'Нет почты для письма';
        }

        return RedEnvelopeIssue::create([
            'red_envelope_id' => $envelopeId,
            'order_id' => $order->id,
            'client_id' => $order->client_id,
            'red_envelope_gift_id' => $gift->id,
            'status' => RedEnvelopeIssue::STATUS_ISSUED,
            'email' => $email !== '' ? $email : null,
            'linked_client_ids' => $linkedIds,
            'issued_at' => now(),
            'note' => $notes !== [] ? implode('. ', $notes) : null,
        ]);
    }

    /** Подарок можно выдать: есть вес, потолок не исчерпан, промокод жив и включён. */
    private function isDrawable(RedEnvelopeGift $gift): bool
    {
        $promo = $gift->promoCode;

        return $gift->weight > 0
            && ! $gift->isExhausted()
            && $promo !== null
            && $promo->deleted_at === null
            && $promo->is_active;
    }

    /** @param  Collection<int, RedEnvelopeGift>  $gifts */
    private function pickGift(Collection $gifts): RedEnvelopeGift
    {
        $total = (int) $gifts->sum('weight');
        $roll = ($this->random)(1, $total);

        foreach ($gifts as $gift) {
            $roll -= $gift->weight;
            if ($roll <= 0) {
                return $gift;
            }
        }

        return $gifts->last();
    }

    /** @return bool true — клиент привязан сейчас, false — уже был привязан */
    private function linkClient(Client $client, int $promoCodeId): bool
    {
        $linked = DB::table('promo_code_client')
            ->where('promo_code_id', $promoCodeId)
            ->where('client_id', $client->id)
            ->exists();
        if ($linked) {
            return false;
        }

        // notified_at остаётся пустым: по нему карточка в ЛК считает срок для промокода на день рождения.
        $client->promoCodes()->attach($promoCodeId);

        return true;
    }
}
