<?php

namespace App\Services\RedEnvelope;

use App\Models\RedEnvelopeIssue;
use App\Models\Task;
use App\Models\TaskPriority;
use App\Models\TaskStatus;
use App\Models\User;
use App\Services\Notifications\TransactionalNotificationDispatcher;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Письмо с подарком из красного конверта: одно на запись журнала, только на почту (как в правилах акции). */
class RedEnvelopeNotificationService
{
    public const EVENT_KEY = 'red_envelope';

    public function __construct(
        private readonly RedEnvelopeMailBuilder $mailBuilder,
        private readonly TransactionalNotificationDispatcher $dispatcher,
    ) {}

    /** @return bool письмо поставлено в очередь сейчас */
    public function sendGift(RedEnvelopeIssue $issue): bool
    {
        if ($issue->status === RedEnvelopeIssue::STATUS_NO_GIFT) {
            $this->createManagerTask($issue, 'Красный конверт: подарки исчерпаны', 'Заказ подошёл под акцию, но подарков в конверте не осталось. Клиент участвует в розыгрыше без сертификата, ему нужно написать вручную.');

            return false;
        }

        if ($issue->status !== RedEnvelopeIssue::STATUS_ISSUED || ! $issue->red_envelope_gift_id) {
            return false;
        }

        $email = trim((string) $issue->email);
        if ($email === '') {
            $this->createManagerTask($issue, 'Красный конверт: нет почты для письма', 'Подарок выдан и виден в личном кабинете, но письмо отправить некуда: в заказе нет почты. Свяжитесь с клиентом.');

            return false;
        }

        $content = $this->mailBuilder->build($issue);

        return $this->dispatcher->dispatch(
            self::EVENT_KEY,
            'red_envelope_issue',
            (int) $issue->id,
            ['channel' => 'email', 'source' => 'email', 'recipient_id' => $email],
            $content['message'],
            [
                'type' => 'red_envelope_gift',
                'order_id' => $issue->order_id,
                'subject' => $content['subject'],
                'html' => $content['html'],
            ],
        );
    }

    /** Задача менеджерам по заказу. Сбой создания задачи не должен ломать выдачу. */
    public function createManagerTask(RedEnvelopeIssue $issue, string $title, string $description): void
    {
        try {
            $status = TaskStatus::query()->where('slug', 'novyi')->first() ?? TaskStatus::query()->orderBy('order')->first();
            $priority = TaskPriority::query()->where('slug', 'vysokii')->first() ?? TaskPriority::query()->orderByDesc('level')->first();
            $creator = User::query()->orderBy('id')->value('id');
            if (! $status || ! $priority || ! $creator) {
                Log::warning('Красный конверт: задача не создана, нет статуса, приоритета или пользователя', ['issue_id' => $issue->id]);

                return;
            }

            // Одна задача на запись журнала: повторная отправка не плодит дубли.
            $exists = Task::query()->where('order_id', $issue->order_id)->where('title', $title)->exists();
            if ($exists) {
                return;
            }

            Task::create([
                'title' => $title,
                'description' => $description,
                'status_id' => $status->id,
                'priority_id' => $priority->id,
                'creator_id' => $creator,
                'order_id' => $issue->order_id,
            ]);
        } catch (Throwable $exception) {
            Log::warning('Красный конверт: не удалось создать задачу', ['issue_id' => $issue->id, 'error' => $exception->getMessage()]);
        }
    }
}
