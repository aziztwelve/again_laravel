<?php

namespace App\Services\RedEnvelope;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\RedEnvelopeIssue;
use App\Services\Notifications\OrderMessageText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Отзыв сертификата «Красного конверта» (п. 7 правил акции): после отмены заказа, а при возврате или правке
 * состава, когда товаров осталось меньше порога конверта, решает менеджер («Отозвать» или «Оставить»).
 * Уже потраченный сертификат не отзывается.
 */
class RedEnvelopeRevokeService
{
    public const OUTCOME_REVOKED = 'revoked';
    public const OUTCOME_USED = 'used';
    public const OUTCOME_SKIPPED = 'skipped';

    public function __construct(
        private readonly RedEnvelopeIssueService $issues,
        private readonly RedEnvelopeNotificationService $notifications,
    ) {}

    /** Заказ отменён: сертификаты за него отзываются сразу (кроме тех, что менеджер велел оставить). */
    public function revokeForCancelledOrder(Order $order): void
    {
        RedEnvelopeIssue::query()
            ->where('order_id', $order->id)
            ->where('status', RedEnvelopeIssue::STATUS_ISSUED)
            ->where('keep', false)
            ->get()
            ->each(fn (RedEnvelopeIssue $issue) => $this->revoke($issue, 'Заказ отменён'));
    }

    /**
     * Отозвать подарок: запись журнала получает статус «отозван», слот потолка выдач освобождается, клиент
     * отвязывается от общего промокода, если другие выдачи его не держат. Потраченный сертификат не трогаем.
     *
     * @return string OUTCOME_*
     */
    public function revoke(RedEnvelopeIssue $issue, string $reason): string
    {
        return DB::transaction(function () use ($issue, $reason): string {
            $issue = RedEnvelopeIssue::query()->lockForUpdate()->with('gift')->find($issue->id);
            if (! $issue || $issue->status !== RedEnvelopeIssue::STATUS_ISSUED || ! $issue->gift) {
                return self::OUTCOME_SKIPPED;
            }

            $promoId = $issue->gift->promo_code_id;
            if ($issue->client_id && $this->isUsedBy($promoId, $issue->client_id)) {
                $issue->update([
                    'needs_review' => false,
                    'review_note' => null,
                    'note' => trim(($issue->note ? $issue->note.'. ' : '').'Сертификат уже потрачен, не отозван'),
                ]);

                return self::OUTCOME_USED;
            }

            $issue->update([
                'status' => RedEnvelopeIssue::STATUS_REVOKED,
                'revoked_at' => now(),
                'revoke_reason' => $reason,
                'needs_review' => false,
                'review_note' => null,
            ]);

            // Слот потолка выдач освобождается: сертификат больше не на руках.
            $issue->gift()->where('drops_count', '>', 0)->decrement('drops_count');

            $this->detachClients($issue, $promoId);

            return self::OUTCOME_REVOKED;
        });
    }

    /** Менеджер оставил сертификат: проверка по этому заказу больше не тревожит и отмена его не отзывает. */
    public function keep(RedEnvelopeIssue $issue): void
    {
        if ($issue->status === RedEnvelopeIssue::STATUS_ISSUED) {
            $issue->update(['keep' => true, 'needs_review' => false, 'review_note' => null]);
        }
    }

    /**
     * Проверка заказа после возврата, смены статуса или правки состава. Сертификат не отзывается сам: если заказ
     * больше не подходит под акцию, выдача получает пометку «нужно решение», менеджеру ставится задача.
     */
    public function reviewOrder(Order $order): void
    {
        $issues = RedEnvelopeIssue::query()
            ->with('envelope')
            ->where('order_id', $order->id)
            ->where('status', RedEnvelopeIssue::STATUS_ISSUED)
            ->where('keep', false)
            ->get();

        foreach ($issues as $issue) {
            $reason = $this->riskReason($order, $issue);

            if ($reason === null) {
                if ($issue->needs_review) {
                    $issue->update(['needs_review' => false, 'review_note' => null]);
                }

                continue;
            }

            $newlyFlagged = ! $issue->needs_review;
            if ($newlyFlagged || $issue->review_note !== $reason) {
                $issue->update(['needs_review' => true, 'review_note' => $reason]);
            }

            if ($newlyFlagged) {
                $this->notifications->createManagerTask(
                    $issue,
                    'Красный конверт: решите судьбу сертификата',
                    $reason.'. Откройте заказ и выберите «Отозвать сертификат» или «Оставить» (если вернули товар ненадлежащего качества, сертификат сохраняется).'
                );
            }
        }
    }

    /** Почему заказ больше не подходит под акцию; null — всё в порядке. */
    public function riskReason(Order $order, RedEnvelopeIssue $issue): ?string
    {
        if (in_array($order->status, [OrderStatus::PRODUCT_RETURN, OrderStatus::RETURN_PAYMENT], true)) {
            return 'Заказ в статусе «'.$order->status->label().'»';
        }

        if ($order->payment_status === PaymentStatus::REFUNDED) {
            return 'Оплата заказа возвращена';
        }

        $threshold = (float) $issue->envelope->min_order_amount;
        $amount = $this->issues->qualifyingAmount($order);
        if ($amount < $threshold) {
            return 'Остаток товаров '.OrderMessageText::money($amount).' меньше порога акции '.OrderMessageText::money($threshold);
        }

        return null;
    }

    private function isUsedBy(int $promoCodeId, int $clientId): bool
    {
        return DB::table('promo_code_usages')
            ->where('promo_code_id', $promoCodeId)
            ->where('client_id', $clientId)
            ->whereNull('deleted_at')
            ->exists();
    }

    /** Отвязать от промокода клиентов этой выдачи, если ни одна другая выдача и ни одно использование их не держит. */
    private function detachClients(RedEnvelopeIssue $issue, int $promoCodeId): void
    {
        $candidates = collect(array_merge([$issue->client_id], (array) $issue->linked_client_ids))
            ->filter()->map(fn ($id) => (int) $id)->unique();
        if ($candidates->isEmpty()) {
            return;
        }

        $others = RedEnvelopeIssue::query()
            ->where('status', RedEnvelopeIssue::STATUS_ISSUED)
            ->where('id', '!=', $issue->id)
            ->whereHas('gift', fn ($query) => $query->where('promo_code_id', $promoCodeId))
            ->get(['client_id', 'linked_client_ids']);

        foreach ($candidates as $clientId) {
            $heldElsewhere = $others->contains(
                fn (RedEnvelopeIssue $other) => (int) $other->client_id === $clientId
                    || in_array($clientId, array_map('intval', (array) $other->linked_client_ids), true)
            );

            if ($heldElsewhere || $this->isUsedBy($promoCodeId, $clientId)) {
                continue;
            }

            DB::table('promo_code_client')
                ->where('promo_code_id', $promoCodeId)
                ->where('client_id', $clientId)
                ->delete();
        }
    }

    /** Запись о сбое, чтобы отзыв не ломал сохранение заказа. */
    public function logFailure(string $what, Order $order, \Throwable $exception): void
    {
        Log::error('Красный конверт: '.$what, ['order_id' => $order->id, 'error' => $exception->getMessage()]);
    }
}
