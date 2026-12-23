<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ступень акции: от min_quantity штук действует скидка discount_percent. */
class PromotionTier extends Model
{
    protected $fillable = ['promotion_id', 'min_quantity', 'discount_percent'];

    protected $casts = [
        'min_quantity' => 'integer',
        'discount_percent' => 'float',
    ];

    public function promotion(): BelongsTo
    {
        return $this->belongsTo(Promotion::class);
    }
}
