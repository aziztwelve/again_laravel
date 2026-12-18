<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Розыгрыш призов акции: победители, запасные и снимок списка участников на момент розыгрыша. */
class RedEnvelopeDraw extends Model
{
    protected $fillable = [
        'red_envelope_id',
        'drawn_by',
        'drawn_at',
        'winners_count',
        'reserves_count',
        'participants_count',
        'result',
        'participants',
        'note',
    ];

    protected $casts = [
        'drawn_at' => 'datetime',
        'winners_count' => 'integer',
        'reserves_count' => 'integer',
        'participants_count' => 'integer',
        'result' => 'array',
        'participants' => 'array',
    ];

    public function envelope(): BelongsTo
    {
        return $this->belongsTo(RedEnvelope::class, 'red_envelope_id')->withTrashed();
    }

    public function drawnBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'drawn_by');
    }
}
