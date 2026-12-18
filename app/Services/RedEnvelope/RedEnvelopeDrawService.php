<?php

namespace App\Services\RedEnvelope;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\RedEnvelope;
use App\Models\RedEnvelopeDraw;
use App\Models\RedEnvelopeIssue;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Розыгрыш призов среди оплаченных заказов акции (правила, раздел 4): каждому заказу порядковый номер, генератор
 * случайных чисел выбирает победителей и запасных, один покупатель получает не больше одного приза.
 */
class RedEnvelopeDrawService
{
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
     * Участники: заказы акции с подарком или без него, кроме отозванных, отменённых и возвращённых.
     * Порядок — по номеру записи журнала; позиция в списке (с 1) и есть порядковый номер участника.
     *
     * @return Collection<int, RedEnvelopeIssue>
     */
    public function participants(RedEnvelope $envelope): Collection
    {
        return RedEnvelopeIssue::query()
            ->where('red_envelope_id', $envelope->id)
            ->whereIn('status', [RedEnvelopeIssue::STATUS_ISSUED, RedEnvelopeIssue::STATUS_NO_GIFT])
            ->whereHas('order', fn ($order) => $order
                ->whereNotIn('status', [OrderStatus::CANCELLED->value, OrderStatus::PRODUCT_RETURN->value, OrderStatus::RETURN_PAYMENT->value])
                ->where('payment_status', '!=', PaymentStatus::REFUNDED->value))
            ->with([
                'order:id,order_number,status,total_amount,paid_at,email',
                'client:id,email',
                'client.profile:id,client_id,first_name,last_name,phone',
                'gift.promoCode:id,code,discount_amount',
            ])
            ->orderBy('id')
            ->get()
            ->values();
    }

    /**
     * Провести розыгрыш и сохранить результат.
     *
     * @throws \DomainException если уникальных покупателей меньше, чем победителей
     */
    public function draw(RedEnvelope $envelope, int $winners, int $reserves, ?int $userId = null): RedEnvelopeDraw
    {
        $participants = $this->participants($envelope);

        $numbers = [];
        foreach ($participants as $index => $issue) {
            $numbers[$issue->id] = $index + 1;
        }

        $pool = $participants->all();
        $takenKeys = [];
        $picked = [];

        for ($i = 0, $total = $winners + $reserves; $i < $total; $i++) {
            $candidates = array_values(array_filter(
                $pool,
                fn (RedEnvelopeIssue $issue) => array_intersect($this->personKeys($issue), $takenKeys) === []
            ));
            if ($candidates === []) {
                break;
            }

            $chosen = $candidates[($this->random)(0, count($candidates) - 1)];
            $takenKeys = array_merge($takenKeys, $this->personKeys($chosen));
            $picked[] = $chosen;
        }

        if (count($picked) < $winners) {
            throw new \DomainException('Для розыгрыша не хватает участников: нужно минимум '.$winners.' разных покупателей, найдено '.count($picked).'.');
        }

        $result = [];
        foreach ($picked as $index => $issue) {
            $isWinner = $index < $winners;
            $result[] = [
                'place' => $isWinner ? 'winner' : 'reserve',
                'position' => $isWinner ? $index + 1 : $index - $winners + 1,
                'number' => $numbers[$issue->id],
                'issue_id' => $issue->id,
                'order_id' => $issue->order_id,
                'client_id' => $issue->client_id,
            ];
        }

        return DB::transaction(fn () => RedEnvelopeDraw::create([
            'red_envelope_id' => $envelope->id,
            'drawn_by' => $userId,
            'drawn_at' => now(),
            'winners_count' => $winners,
            'reserves_count' => max(0, count($picked) - $winners),
            'participants_count' => $participants->count(),
            'result' => $result,
            'participants' => $participants->map(fn (RedEnvelopeIssue $issue) => [$numbers[$issue->id], $issue->id, $issue->order_id, $issue->client_id])->all(),
        ]));
    }

    /**
     * Признаки одного и того же покупателя: клиент и почта (разные заказы одного человека могут быть оформлены на
     * разных клиентов, но на одну почту).
     *
     * @return array<int, string>
     */
    private function personKeys(RedEnvelopeIssue $issue): array
    {
        $keys = [];
        if ($issue->client_id) {
            $keys[] = 'client:'.$issue->client_id;
        }
        foreach ([$issue->email, $issue->order?->email, $issue->client?->email] as $email) {
            $email = mb_strtolower(trim((string) $email));
            if ($email !== '') {
                $keys[] = 'email:'.$email;
            }
        }

        return $keys !== [] ? array_values(array_unique($keys)) : ['issue:'.$issue->id];
    }
}
