<?php

namespace App\Services\RedEnvelope;

use App\Models\NotificationDispatch;
use App\Models\RedEnvelopeIssue;
use App\Models\Task;
use App\Models\TaskPriority;
use App\Models\TaskStatus;
use App\Models\User;
use App\Services\Notifications\Jobs\SendNotificationJob;
use App\Services\Notifications\TransactionalNotificationDispatcher;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Письмо с подарком из красного конверта: одно на запись журнала, только на почту (как в правилах акции). */
class RedEnvelopeNotificationService
{
    public const EVENT_KEY = 'red_envelope';

    /**
     * Через сколько минут после выдачи подарка пробовать отправить письмо ещё раз, если первая отправка не удалась.
     * Почтовый сервер иногда отвечает временным отказом (451 «try again later»), и без повтора письмо терялось бы навсегда.
     */
    public const RETRY_AFTER_MINUTES = [5, 30, 120, 360, 1440];

    /** Сколько минут запас после последней попытки, прежде чем звать менеджера. */
    private const GIVE_UP_AFTER_LAST_RETRY_MINUTES = 60;

    /** Письма старше этого срока (7 суток) больше не трогаем. */
    private const RETRY_HORIZON_MINUTES = 7 * 24 * 60;

    /**
     * Отправка, застрявшая в очереди дольше этого, считается потерянной. Должно быть больше самой длинной паузы
     * между повторами самой задачи отправки (последняя в SendNotificationJob::EMAIL_RETRY_DELAYS — час),
     * иначе письмо, которое задача ещё повторяет, ушло бы второй раз.
     */
    private const STUCK_QUEUED_MINUTES = 90;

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

    /**
     * Повторная отправка писем, которые не ушли (статус «failed») или застряли в очереди. Одна попытка на окно из
     * RETRY_AFTER_MINUTES, счётчик попыток не нужен: окно считается по времени выдачи, а попытка по `updated_at` отправки.
     * Если не помогла и последняя попытка, создаётся одна задача менеджеру.
     *
     * @return array{retried:int, tasks:int}
     */
    public function retryFailedLetters(?CarbonInterface $now = null): array
    {
        $now = $now ?? now();
        $retried = 0;
        $tasks = 0;

        $candidates = NotificationDispatch::query()
            ->where('event_key', self::EVENT_KEY)
            ->where('entity_type', 'red_envelope_issue')
            ->where('channel', 'email')
            ->whereIn('status', ['failed', 'queued'])
            ->get();

        foreach ($candidates as $dispatch) {
            try {
                $stuck = $dispatch->status === 'queued'
                    && $dispatch->updated_at->getTimestamp() <= $now->getTimestamp() - self::STUCK_QUEUED_MINUTES * 60;
                if ($dispatch->status !== 'failed' && ! $stuck) {
                    continue;
                }

                $issue = RedEnvelopeIssue::query()->find($dispatch->entity_id);
                if (! $issue || $issue->status !== RedEnvelopeIssue::STATUS_ISSUED || ! $issue->red_envelope_gift_id || ! $issue->issued_at) {
                    continue;
                }
                $email = trim((string) $issue->email);
                if ($email === '' || $email !== $dispatch->recipient_id) {
                    continue;
                }

                $issuedAt = $issue->issued_at->getTimestamp();
                $elapsedMinutes = ($now->getTimestamp() - $issuedAt) / 60;
                if ($elapsedMinutes > self::RETRY_HORIZON_MINUTES) {
                    continue;
                }
                $windowStart = null;
                foreach (self::RETRY_AFTER_MINUTES as $minutes) {
                    if ($minutes <= $elapsedMinutes) {
                        $windowStart = $issuedAt + $minutes * 60;
                    }
                }
                if ($windowStart === null) {
                    continue;
                }

                if ($dispatch->updated_at->getTimestamp() >= $windowStart) {
                    // В этом окне уже пробовали. После последнего окна и запаса зовём менеджера.
                    if ($elapsedMinutes >= max(self::RETRY_AFTER_MINUTES) + self::GIVE_UP_AFTER_LAST_RETRY_MINUTES) {
                        $title = 'Красный конверт: письмо не доставлено';
                        if (! Task::query()->where('order_id', $issue->order_id)->where('title', $title)->exists()) {
                            $this->createManagerTask($issue, $title, 'Письмо с сертификатом не удалось отправить за сутки несколько раз. Сертификат выдан и виден в личном кабинете клиента. Проверьте почту в заказе и сообщите код клиенту другим способом.');
                            $tasks++;
                        }
                    }

                    continue;
                }

                $content = $this->mailBuilder->build($issue);
                $dispatch->status = 'queued';
                $dispatch->updated_at = $now;
                $dispatch->save();
                SendNotificationJob::dispatch('email', $email, $content['message'], [
                    'type' => 'red_envelope_gift',
                    'order_id' => $issue->order_id,
                    'subject' => $content['subject'],
                    'html' => $content['html'],
                    'notification_dispatch_id' => $dispatch->id,
                ]);
                $retried++;
            } catch (Throwable $exception) {
                Log::warning('Красный конверт: не удалось повторить отправку письма', ['dispatch_id' => $dispatch->id, 'error' => $exception->getMessage()]);
            }
        }

        return ['retried' => $retried, 'tasks' => $tasks];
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
