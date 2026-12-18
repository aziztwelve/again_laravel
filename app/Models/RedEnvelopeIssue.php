<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Журнал: один заказ — один конверт. Запись есть у каждого заказа, подошедшего под акцию, даже без подарка. */
class RedEnvelopeIssue extends Model
{
    public const STATUS_ISSUED = 'issued';
    public const STATUS_NO_GIFT = 'no_gift';
    public const STATUS_REVOKED = 'revoked';

    protected $fillable = [
        'red_envelope_id',
        'order_id',
        'client_id',
        'red_envelope_gift_id',
        'status',
        'email',
        'issued_at',
        'revoked_at',
        'revoke_reason',
        'keep',
        'needs_review',
        'review_note',
        'linked_client_ids',
        'note',
    ];

    protected $casts = [
        'issued_at' => 'datetime',
        'revoked_at' => 'datetime',
        'keep' => 'boolean',
        'needs_review' => 'boolean',
        'linked_client_ids' => 'array',
    ];

    public function envelope(): BelongsTo
    {
        return $this->belongsTo(RedEnvelope::class, 'red_envelope_id')->withTrashed();
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function gift(): BelongsTo
    {
        return $this->belongsTo(RedEnvelopeGift::class, 'red_envelope_gift_id');
    }
}
