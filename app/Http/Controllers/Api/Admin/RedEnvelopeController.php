<?php

namespace App\Http\Controllers\Api\Admin;

use App\Helpers\PaginationHelper;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\NotificationDispatch;
use App\Models\PromoCode;
use App\Models\RedEnvelope;
use App\Models\RedEnvelopeGift;
use App\Models\RedEnvelopeIssue;
use App\Models\User;
use App\Services\RedEnvelope\RedEnvelopeMailBuilder;
use App\Services\RedEnvelope\RedEnvelopeNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Support\PublicUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Админка акции «Красный конверт»: конверты, подарки (общие промокоды) и журнал выдач.
 * Токен Sanctum бывает и у покупателя, поэтому каждый метод проверяет, что запрос от сотрудника.
 */
class RedEnvelopeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->staffOnly($request);

        $query = RedEnvelope::query()
            ->withCount([
                'gifts',
                'issues as issued_count' => fn ($q) => $q->where('status', RedEnvelopeIssue::STATUS_ISSUED),
                'issues as no_gift_count' => fn ($q) => $q->where('status', RedEnvelopeIssue::STATUS_NO_GIFT),
                'issues as revoked_count' => fn ($q) => $q->where('status', RedEnvelopeIssue::STATUS_REVOKED),
            ])
            ->with(['gifts.promoCode:id,code,discount_amount,discount_type']);

        if ($request->filled('search')) {
            $query->where('name', 'like', '%'.$request->string('search').'%');
        }
        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $envelopes = $query->orderByDesc('id')->paginate(max(1, min(100, (int) $request->get('per_page', 15))));

        return response()->json([
            'data' => collect($envelopes->items())->map(fn (RedEnvelope $envelope) => $this->present($envelope))->all(),
            'meta' => PaginationHelper::format($envelopes),
        ]);
    }

    public function show(Request $request, RedEnvelope $redEnvelope): JsonResponse
    {
        $this->staffOnly($request);

        return response()->json(['success' => true, 'data' => $this->present($this->loaded($redEnvelope))]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->staffOnly($request);
        $data = $this->validated($request);

        $envelope = DB::transaction(function () use ($data) {
            $envelope = RedEnvelope::create($this->envelopeFields($data));
            $this->syncGifts($envelope, $data['gifts'] ?? []);

            return $envelope;
        });

        return response()->json([
            'success' => true,
            'message' => 'Конверт создан',
            'data' => $this->present($this->loaded($envelope)),
        ], 201);
    }

    public function update(Request $request, RedEnvelope $redEnvelope): JsonResponse
    {
        $this->staffOnly($request);
        $data = $this->validated($request);

        DB::transaction(function () use ($redEnvelope, $data) {
            $redEnvelope->update($this->envelopeFields($data));
            if (array_key_exists('gifts', $data)) {
                $this->syncGifts($redEnvelope, $data['gifts']);
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Конверт сохранён',
            'data' => $this->present($this->loaded($redEnvelope->refresh())),
        ]);
    }

    /** Мягкое удаление: уже выданные сертификаты не отзываются. */
    public function destroy(Request $request, RedEnvelope $redEnvelope): JsonResponse
    {
        $this->staffOnly($request);
        $redEnvelope->delete();

        return response()->json(['success' => true, 'message' => 'Конверт удалён']);
    }

    public function toggleActive(Request $request, RedEnvelope $redEnvelope): JsonResponse
    {
        $this->staffOnly($request);
        $redEnvelope->update(['is_active' => ! $redEnvelope->is_active]);

        return response()->json([
            'success' => true,
            'message' => $redEnvelope->is_active ? 'Конверт включён' : 'Конверт выключен',
            'data' => $this->present($this->loaded($redEnvelope)),
        ]);
    }

    /** Журнал выдач: GET /red-envelopes/{id}/issues */
    public function issues(Request $request, RedEnvelope $redEnvelope): JsonResponse
    {
        $this->staffOnly($request);

        $query = $redEnvelope->issues()
            ->with(['order:id,order_number,total_amount,paid_at,created_at', 'client:id,email', 'client.profile:id,client_id,first_name,last_name,phone', 'gift.promoCode:id,code,discount_amount'])
            ->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        $issues = $query->paginate(max(1, min(100, (int) $request->get('per_page', 20))));

        $dispatches = NotificationDispatch::query()
            ->where('event_key', RedEnvelopeNotificationService::EVENT_KEY)
            ->where('entity_type', 'red_envelope_issue')
            ->whereIn('entity_id', collect($issues->items())->pluck('id'))
            ->pluck('status', 'entity_id');

        $usedClients = DB::table('promo_code_usages')
            ->whereNull('deleted_at')
            ->whereIn('promo_code_id', collect($issues->items())->map(fn ($i) => $i->gift?->promo_code_id)->filter()->unique())
            ->get(['promo_code_id', 'client_id'])
            ->groupBy('promo_code_id');

        return response()->json([
            'data' => collect($issues->items())->map(function (RedEnvelopeIssue $issue) use ($dispatches, $usedClients) {
                $promoId = $issue->gift?->promo_code_id;

                return [
                    'id' => $issue->id,
                    'status' => $issue->status,
                    'order_id' => $issue->order_id,
                    'order_number' => $issue->order?->order_number ?? $issue->order_id,
                    'order_amount' => $issue->order?->total_amount,
                    'client_id' => $issue->client_id,
                    'client_name' => trim(($issue->client?->profile?->first_name ?? '').' '.($issue->client?->profile?->last_name ?? '')) ?: null,
                    'client_email' => $issue->client?->email,
                    'email' => $issue->email,
                    'email_status' => $dispatches[$issue->id] ?? null,
                    'promo_code' => $issue->gift?->promoCode?->code,
                    'amount' => $issue->gift?->promoCode?->discount_amount,
                    'used' => $promoId && $issue->client_id
                        ? ($usedClients[$promoId] ?? collect())->contains('client_id', $issue->client_id)
                        : false,
                    'keep' => $issue->keep,
                    'needs_review' => $issue->needs_review,
                    'review_note' => $issue->review_note,
                    'note' => $issue->note,
                    'issued_at' => $issue->issued_at?->format('Y-m-d\TH:i:s'),
                    'revoked_at' => $issue->revoked_at?->format('Y-m-d\TH:i:s'),
                    'revoke_reason' => $issue->revoke_reason,
                ];
            })->all(),
            'meta' => PaginationHelper::format($issues),
        ]);
    }

    /** Картинка сертификата для письма: POST /red-envelopes/email-images */
    public function uploadEmailImage(Request $request): JsonResponse
    {
        $this->staffOnly($request);
        $request->validate(
            ['image' => 'required|image|mimes:jpeg,png,jpg|max:3072'],
            ['image.required' => 'Выберите картинку.', 'image.image' => 'Файл должен быть картинкой.', 'image.mimes' => 'Подойдут jpg и png.', 'image.max' => 'Картинка не больше 3 МБ.']
        );

        $stored = $request->file('image')->store('red_envelope_emails', 'public');

        return response()->json(['success' => true, 'path' => 'storage/'.$stored, 'url' => PublicUrl::to('storage/'.$stored)], 201);
    }

    /** Предпросмотр письма по ещё не сохранённым данным формы: POST /red-envelopes/preview-letter */
    public function previewLetter(Request $request, RedEnvelopeMailBuilder $builder): JsonResponse
    {
        $this->staffOnly($request);
        $data = $request->validate([
            'promo_code_id' => ['required', 'integer', Rule::exists('promo_codes', 'id')->whereNull('deleted_at')],
            'name' => 'nullable|string|max:100',
            'guest' => 'nullable|boolean',
            'email_link_url' => 'nullable|string|max:500',
            'email_button_label' => 'nullable|string|max:100',
            'email_prize_text' => 'nullable|string|max:2000',
            'email_footnote' => 'nullable|string|max:2000',
            'email_subject' => 'nullable|string|max:255',
            'email_preheader' => 'nullable|string|max:255',
            'email_intro' => 'nullable|string|max:2000',
            'email_body' => 'nullable|string|max:4000',
            'email_signoff' => 'nullable|string|max:255',
            'email_image' => 'nullable|string|max:255',
        ]);

        $envelope = new RedEnvelope(collect($data)->only(['email_link_url', 'email_button_label', 'email_prize_text', 'email_footnote'])->all());
        $gift = new RedEnvelopeGift(collect($data)->only(['email_subject', 'email_preheader', 'email_intro', 'email_body', 'email_signoff', 'email_image'])->all());
        $gift->setRelation('promoCode', PromoCode::query()->findOrFail($data['promo_code_id']));

        $letter = $builder->buildFromParts(
            $envelope,
            $gift,
            (string) ($data['name'] ?? ''),
            new Client(['verified_at' => ! empty($data['guest']) ? null : now()])
        );

        return response()->json(['success' => true, 'data' => ['subject' => $letter['subject'], 'html' => $letter['html']]]);
    }

    private function staffOnly(Request $request): void
    {
        abort_unless($request->user() instanceof User, 403);
    }

    private function loaded(RedEnvelope $envelope): RedEnvelope
    {
        return $envelope->loadCount([
            'gifts',
            'issues as issued_count' => fn ($q) => $q->where('status', RedEnvelopeIssue::STATUS_ISSUED),
            'issues as no_gift_count' => fn ($q) => $q->where('status', RedEnvelopeIssue::STATUS_NO_GIFT),
            'issues as revoked_count' => fn ($q) => $q->where('status', RedEnvelopeIssue::STATUS_REVOKED),
        ])->load(['gifts.promoCode:id,code,discount_amount,discount_type,starts_at,expires_at,min_order_amount,is_active']);
    }

    /** @return array<string, mixed> */
    private function present(RedEnvelope $envelope): array
    {
        $gifts = $envelope->gifts;
        $totalWeight = (int) $gifts->sum('weight');

        return array_merge($envelope->toArray(), [
            'gifts' => $gifts->map(fn (RedEnvelopeGift $gift) => array_merge($gift->toArray(), [
                'share_percent' => $totalWeight > 0 ? round($gift->weight / $totalWeight * 100, 1) : 0,
                'exhausted' => $gift->isExhausted(),
                'promo_code' => $gift->promoCode,
            ]))->values()->all(),
        ]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'starts_at' => 'nullable|date',
            'ends_at' => 'nullable|date|after_or_equal:starts_at',
            'paid_grace_minutes' => 'nullable|integer|min:0|max:1440',
            'is_active' => 'nullable|boolean',
            'min_order_amount' => 'required|numeric|gt:0|max:99999999',
            'email_link_url' => 'nullable|url|max:500',
            'email_button_label' => 'nullable|string|max:100',
            'email_prize_text' => 'nullable|string|max:2000',
            'email_footnote' => 'nullable|string|max:2000',
            'gifts' => 'sometimes|array|max:'.RedEnvelope::MAX_GIFTS,
            'gifts.*.promo_code_id' => [
                'required', 'integer', 'distinct',
                Rule::exists('promo_codes', 'id')->whereNull('deleted_at'),
            ],
            'gifts.*.weight' => 'required|integer|min:1|max:65000',
            'gifts.*.drop_limit' => 'nullable|integer|min:1',
            'gifts.*.email_subject' => 'nullable|string|max:255',
            'gifts.*.email_preheader' => 'nullable|string|max:255',
            'gifts.*.email_intro' => 'nullable|string|max:2000',
            'gifts.*.email_body' => 'nullable|string|max:4000',
            'gifts.*.email_signoff' => 'nullable|string|max:255',
            'gifts.*.email_image' => 'nullable|string|max:255',
        ], [
            'name.required' => 'Укажите название конверта.',
            'ends_at.after_or_equal' => 'Дата окончания должна быть не раньше даты начала.',
            'min_order_amount.required' => 'Укажите сумму заказа, от которой дарим подарок.',
            'min_order_amount.gt' => 'Сумма заказа должна быть больше нуля.',
            'gifts.max' => 'В конверте не больше '.RedEnvelope::MAX_GIFTS.' подарков.',
            'gifts.*.promo_code_id.distinct' => 'Один промокод нельзя добавить в конверт дважды.',
            'gifts.*.promo_code_id.exists' => 'Промокод не найден.',
            'gifts.*.weight.min' => 'Вес подарка должен быть не меньше 1.',
        ]);
    }

    /** @return array<string, mixed> */
    private function envelopeFields(array $data): array
    {
        $fields = collect($data)->except('gifts')->all();
        if (array_key_exists('is_active', $fields)) {
            $fields['is_active'] = (bool) $fields['is_active'];
        }
        if (array_key_exists('paid_grace_minutes', $fields) && $fields['paid_grace_minutes'] === null) {
            unset($fields['paid_grace_minutes']);
        }

        return $fields;
    }

    /** Набор подарков заменяется целиком; счётчик выдач у оставшихся подарков не сбрасывается. */
    private function syncGifts(RedEnvelope $envelope, array $gifts): void
    {
        $keep = [];
        foreach ($gifts as $row) {
            $gift = RedEnvelopeGift::query()->firstOrNew([
                'red_envelope_id' => $envelope->id,
                'promo_code_id' => $row['promo_code_id'],
            ]);
            $gift->fill(collect($row)->except('promo_code_id')->all())->save();
            $keep[] = $gift->id;
        }

        RedEnvelopeGift::query()
            ->where('red_envelope_id', $envelope->id)
            ->whereNotIn('id', $keep)
            ->delete();
    }
}
