<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\RedEnvelopeIssue;
use App\Models\User;
use App\Services\RedEnvelope\RedEnvelopeIssueService;
use App\Services\RedEnvelope\RedEnvelopeRevokeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Записи журнала акции «Красный конверт»: что видно в карточке заказа и решения менеджера по сертификату
 * («Отозвать» / «Оставить»). Токен Sanctum бывает и у покупателя, поэтому каждый метод проверяет сотрудника.
 */
class RedEnvelopeIssueController extends Controller
{
    public function __construct(
        private readonly RedEnvelopeRevokeService $revoker,
        private readonly RedEnvelopeIssueService $issues,
    ) {}

    /** Участие заказа в акции: GET /red-envelope-issues/by-order/{order} */
    public function forOrder(Request $request, Order $order): JsonResponse
    {
        $this->staffOnly($request);
        $order->loadMissing('items.product');

        $issues = RedEnvelopeIssue::query()
            ->with(['envelope', 'gift.promoCode:id,code,discount_amount'])
            ->where('order_id', $order->id)
            ->orderBy('id')
            ->get();

        $amount = $this->issues->qualifyingAmount($order);

        return response()->json(['data' => $issues->map(function (RedEnvelopeIssue $issue) use ($amount) {
            $promoId = $issue->gift?->promo_code_id;

            return [
                'id' => $issue->id,
                'envelope_id' => $issue->red_envelope_id,
                'envelope_name' => $issue->envelope?->name,
                'status' => $issue->status,
                'promo_code' => $issue->gift?->promoCode?->code,
                'amount' => $issue->gift?->promoCode?->discount_amount,
                'needs_review' => $issue->needs_review,
                'review_note' => $issue->review_note,
                'keep' => $issue->keep,
                'note' => $issue->note,
                'revoke_reason' => $issue->revoke_reason,
                'used' => $promoId && $issue->client_id
                    ? DB::table('promo_code_usages')->where('promo_code_id', $promoId)->where('client_id', $issue->client_id)->whereNull('deleted_at')->exists()
                    : false,
                'items_amount' => $amount,
                'threshold' => $issue->envelope?->min_order_amount,
            ];
        })->all()]);
    }

    /** Отозвать сертификат вручную: POST /red-envelope-issues/{issue}/revoke */
    public function revoke(Request $request, RedEnvelopeIssue $issue): JsonResponse
    {
        $this->staffOnly($request);
        $data = $request->validate(['reason' => 'nullable|string|max:200']);

        $reason = trim('Отозван менеджером. '.($data['reason'] ?? ''));
        $outcome = $this->revoker->revoke($issue, $reason);

        $message = match ($outcome) {
            RedEnvelopeRevokeService::OUTCOME_REVOKED => 'Сертификат отозван, клиент отвязан от кода',
            RedEnvelopeRevokeService::OUTCOME_USED => 'Сертификат уже потрачен, отозвать его нельзя',
            default => 'Сертификат уже отозван или не выдавался',
        };

        return response()->json([
            'success' => $outcome === RedEnvelopeRevokeService::OUTCOME_REVOKED,
            'outcome' => $outcome,
            'message' => $message,
        ]);
    }

    /** Оставить сертификат: POST /red-envelope-issues/{issue}/keep */
    public function keep(Request $request, RedEnvelopeIssue $issue): JsonResponse
    {
        $this->staffOnly($request);
        $this->revoker->keep($issue);

        return response()->json(['success' => true, 'message' => 'Сертификат оставлен, автоматически он больше не отзывается']);
    }

    private function staffOnly(Request $request): void
    {
        abort_unless($request->user() instanceof User, 403);
    }
}
