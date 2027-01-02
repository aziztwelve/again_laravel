<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Log;

Broadcast::channel('conversation.{conversationId}', function ($user, $conversationId) {

    if (!$user) {
        Log::warning('403: user not authenticated for channel', [
            'conversation_id' => $conversationId
        ]);
        return false;
    }

    // Покупатель тоже проходит auth:sanctum, а чаты в админке — только для сотрудников.
    return $user instanceof User;

});

Broadcast::channel('admin.notifications', function ($user) {

    return $user instanceof User;
});


Broadcast::channel('public.conversation.{conversationId}', function ($user, $conversationId) {

    Log::info('Public conversation channel auth', [
        'conversation_id' => $conversationId,
        'is_authenticated' => (bool)$user,
    ]);

    return true;
});
