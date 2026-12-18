<?php

namespace App\Http\Controllers\Api\Admin;

use App\Helpers\PaginationHelper;
use App\Http\Controllers\Controller;
use App\Models\RedEnvelope;
use App\Models\RedEnvelopeDraw;
use App\Models\RedEnvelopeIssue;
use App\Models\User;
use App\Services\RedEnvelope\RedEnvelopeDrawService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/** Розыгрыш призов акции «Красный конверт»: участники, проведение и история. Только для сотрудников. */
class RedEnvelopeRaffleController extends Controller
{
    public function __construct(private readonly RedEnvelopeDrawService $draws) {}

    /** Участники с порядковыми номерами: GET /red-envelopes/{id}/participants */
    public function participants(Request $request, RedEnvelope $redEnvelope): JsonResponse
    {
        $this->staffOnly($request);

        $all = $this->draws->participants($redEnvelope);
        $rows = $all->map(fn (RedEnvelopeIssue $issue, int $index) => $this->presentParticipant($issue, $index + 1));

        $perPage = max(1, min(200, (int) $request->get('per_page', 50)));
        $page = max(1, (int) $request->get('page', 1));
        $paginator = new LengthAwarePaginator($rows->forPage($page, $perPage)->values(), $rows->count(), $perPage, $page);

        return response()->json([
            'data' => $paginator->items(),
            'meta' => array_merge(PaginationHelper::format($paginator), [
                'unique_buyers' => $all->map(fn (RedEnvelopeIssue $i) => $i->client_id ?: 'issue'.$i->id)->unique()->count(),
            ]),
        ]);
    }

    /** Провести розыгрыш: POST /red-envelopes/{id}/draw */
    public function draw(Request $request, RedEnvelope $redEnvelope): JsonResponse
    {
        $this->staffOnly($request);
        $data = $request->validate([
            'winners' => 'nullable|integer|min:1|max:10',
            'reserves' => 'nullable|integer|min:0|max:10',
        ]);

        try {
            $draw = $this->draws->draw($redEnvelope, (int) ($data['winners'] ?? 2), (int) ($data['reserves'] ?? 2), $request->user()->id);
        } catch (\DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Розыгрыш проведён и сохранён', 'data' => $this->presentDraw($draw)], 201);
    }

    /** История розыгрышей: GET /red-envelopes/{id}/draws */
    public function history(Request $request, RedEnvelope $redEnvelope): JsonResponse
    {
        $this->staffOnly($request);

        $draws = RedEnvelopeDraw::query()
            ->with('drawnBy.profile')
            ->where('red_envelope_id', $redEnvelope->id)
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        return response()->json(['data' => $draws->map(fn (RedEnvelopeDraw $draw) => $this->presentDraw($draw))->all()]);
    }

    /** @return array<string, mixed> */
    private function presentParticipant(RedEnvelopeIssue $issue, int $number): array
    {
        $profile = $issue->client?->profile;

        return [
            'number' => $number,
            'issue_id' => $issue->id,
            'order_id' => $issue->order_id,
            'order_number' => $issue->order?->order_number ?? $issue->order_id,
            'order_amount' => $issue->order?->total_amount,
            'client_id' => $issue->client_id,
            'client_name' => trim(($profile?->first_name ?? '').' '.($profile?->last_name ?? '')) ?: null,
            'client_email' => $issue->client?->email,
            'phone' => $profile?->phone,
            'status' => $issue->status,
            'promo_code' => $issue->gift?->promoCode?->code,
            'needs_review' => $issue->needs_review,
        ];
    }

    /** @return array<string, mixed> */
    private function presentDraw(RedEnvelopeDraw $draw): array
    {
        $draw->loadMissing('drawnBy.profile');
        $issues = RedEnvelopeIssue::query()
            ->with(['order:id,order_number,total_amount,email', 'client:id,email', 'client.profile:id,client_id,first_name,last_name,phone', 'gift.promoCode:id,code'])
            ->whereIn('id', collect($draw->result)->pluck('issue_id'))
            ->get()
            ->keyBy('id');

        return [
            'id' => $draw->id,
            'drawn_at' => $draw->drawn_at?->format('Y-m-d\TH:i:s'),
            'drawn_by' => $draw->drawnBy?->full_name ?: $draw->drawnBy?->email,
            'participants_count' => $draw->participants_count,
            'winners_count' => $draw->winners_count,
            'reserves_count' => $draw->reserves_count,
            'result' => collect($draw->result)->map(function (array $entry) use ($issues) {
                $issue = $issues->get($entry['issue_id']);

                return array_merge($entry, $issue ? array_diff_key($this->presentParticipant($issue, $entry['number']), ['number' => 1]) : []);
            })->all(),
        ];
    }

    private function staffOnly(Request $request): void
    {
        abort_unless($request->user() instanceof User, 403);
    }
}
