<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Партия отправлений Почты России, сформированная из админки. */
class PochtaBatch extends Model
{
    /** Статусы, после которых посылка у Почты: у партии можно забирать трек и ставить «Отгружен». */
    public const HANDED_OVER = ['ACCEPTED', 'SENT', 'ARCHIVED'];

    protected $fillable = [
        'name', 'sending_date', 'mail_type', 'mail_category', 'shipments_count',
        'status', 'f103_sent_at', 'synced_at', 'last_error', 'created_by',
    ];

    protected $casts = [
        'sending_date' => 'date',
        'f103_sent_at' => 'datetime',
        'synced_at' => 'datetime',
    ];

    public function shipments(): HasMany
    {
        return $this->hasMany(PochtaShipment::class, 'batch_name', 'name');
    }

    public function isHandedOver(): bool
    {
        return in_array($this->status, self::HANDED_OVER, true);
    }
}
