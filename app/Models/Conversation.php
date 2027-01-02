<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Conversation extends Model
{
    protected $fillable = [
        'source',
        'external_id',
        'contact_name',
        'contact_phone',
        'client_id',
        'assigned_to',
        'status',
        'last_message_at',
        'unread_messages_count'
    ];

    protected $casts = [
        'last_message_at' => 'datetime',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class)->orderBy('created_at');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(ConversationParticipant::class);
    }

    public function lastMessage()
    {
        return $this->hasOne(Message::class)->latest();
    }

    /** Открытый канал живых сообщений чата сайта. Имя знает только браузер, у которого есть ключ чата. */
    public function publicChannelName(): string
    {
        return 'public.conversation.'.substr(hash_hmac('sha256', $this->id.'|'.$this->external_id, config('app.key')), 0, 40);
    }
}
