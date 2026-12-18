<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Подарок конверта: общий промокод с весом (шанс выпадения) и необязательным потолком выдач. */
class RedEnvelopeGift extends Model
{
    protected $fillable = [
        'red_envelope_id',
        'promo_code_id',
        'weight',
        'drop_limit',
        'drops_count',
        'email_subject',
        'email_preheader',
        'email_intro',
        'email_body',
        'email_signoff',
        'email_image',
    ];

    protected $casts = [
        'weight' => 'integer',
        'drop_limit' => 'integer',
        'drops_count' => 'integer',
    ];

    public function envelope(): BelongsTo
    {
        return $this->belongsTo(RedEnvelope::class, 'red_envelope_id');
    }

    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(PromoCode::class)->withTrashed();
    }

    /** Потолок выдач исчерпан. Без потолка подарок не выбывает. */
    public function isExhausted(): bool
    {
        return $this->drop_limit !== null && $this->drops_count >= $this->drop_limit;
    }
}
