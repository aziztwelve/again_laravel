<?php

namespace Tests\Feature\Notifications;

use App\Models\NotificationDispatch;
use App\Services\Notifications\Jobs\SendNotificationJob;
use App\Services\Notifications\NotificationConversationMirrorService;
use App\Services\Notifications\NotificationService;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Queue\Jobs\SyncJob;
use Mockery;
use Tests\TestCase;

/**
 * Письмо, которое не ушло из-за временного отказа почтового сервера (451), отправляется повторно с нарастающей паузой.
 * За две недели на боевом сервере так терялось около 4% писем: запись помечалась failed и больше не трогалась.
 */
class SendNotificationJobEmailRetryTest extends TestCase
{
    use DatabaseTransactions;

    private function dispatchRow(string $channel = 'email'): NotificationDispatch
    {
        return NotificationDispatch::create([
            'event_key' => 'order_paid',
            'entity_type' => 'order',
            'entity_id' => random_int(1000000, 9999999),
            'channel' => $channel,
            'recipient_id' => 'buyer@example.com',
            'status' => 'queued',
        ]);
    }

    private function job(string $channel, NotificationDispatch $dispatch): SendNotificationJob
    {
        return new SendNotificationJob($channel, 'buyer@example.com', 'Текст', [
            'html' => '<p>Письмо</p>', 'subject' => 'Заказ оплачен', 'notification_dispatch_id' => $dispatch->id,
        ]);
    }

    /** Запускает задачу так, как это делает очередь: с номером попытки и перехватом release. */
    private function runJob(SendNotificationJob $job, bool $sendResult, int $attempt, ?int $expectedRelease): void
    {
        $queueJob = Mockery::mock(QueueJob::class);
        $queueJob->shouldReceive('attempts')->andReturn($attempt);
        if ($expectedRelease !== null) {
            $queueJob->shouldReceive('release')->once()->with($expectedRelease);
        } else {
            $queueJob->shouldReceive('release')->never();
        }
        $job->setJob($queueJob);

        $service = Mockery::mock(NotificationService::class);
        $service->shouldReceive('sendViaChannel')->once()->andReturn($sendResult);
        $mirror = Mockery::mock(NotificationConversationMirrorService::class);
        $mirror->shouldReceive('mirror')->times($sendResult ? 1 : 0);

        $job->handle($service, $mirror);
    }

    public function test_a_failed_email_is_released_with_growing_pauses_and_stays_queued(): void
    {
        $dispatch = $this->dispatchRow();
        $job = $this->job('email', $dispatch);

        foreach ([1 => 60, 2 => 300, 3 => 900, 4 => 3600] as $attempt => $delay) {
            $this->runJob($job, false, $attempt, $delay);
            $this->assertSame('queued', $dispatch->fresh()->status, "после попытки {$attempt} запись должна оставаться в очереди");
        }
    }

    public function test_the_last_failed_attempt_marks_the_email_failed_and_is_not_released(): void
    {
        $dispatch = $this->dispatchRow();

        $this->runJob($this->job('email', $dispatch), false, 5, null);

        $this->assertSame('failed', $dispatch->fresh()->status);
    }

    public function test_an_email_that_goes_through_on_a_retry_is_marked_sent(): void
    {
        $dispatch = $this->dispatchRow();
        $job = $this->job('email', $dispatch);

        $this->runJob($job, false, 1, 60);
        $this->runJob($job, true, 2, null);

        $row = $dispatch->fresh();
        $this->assertSame('sent', $row->status);
        $this->assertNotNull($row->sent_at);
    }

    public function test_other_channels_keep_the_old_behaviour_and_fail_at_once(): void
    {
        $dispatch = $this->dispatchRow('telegram');

        $this->runJob($this->job('telegram', $dispatch), false, 1, null);

        $this->assertSame('failed', $dispatch->fresh()->status);
    }

    public function test_without_a_real_queue_the_email_fails_at_once(): void
    {
        // Прямой вызов handle (тесты, ручной запуск) и синхронная очередь: отложить попытку нечем.
        $dispatch = $this->dispatchRow();
        $job = $this->job('email', $dispatch);
        $service = Mockery::mock(NotificationService::class);
        $service->shouldReceive('sendViaChannel')->andReturn(false);
        $mirror = Mockery::mock(NotificationConversationMirrorService::class);

        $job->handle($service, $mirror);
        $this->assertSame('failed', $dispatch->fresh()->status);

        $dispatch2 = $this->dispatchRow();
        $syncJob = $this->job('email', $dispatch2);
        $syncJob->setJob(new SyncJob(app(), '{}', 'sync', 'default'));
        $syncJob->handle($service, $mirror);
        $this->assertSame('failed', $dispatch2->fresh()->status);
    }

    public function test_only_emails_get_the_extra_attempts_in_the_queue_payload(): void
    {
        $this->assertSame(5, $this->job('email', $this->dispatchRow())->tries);
        $this->assertNull($this->job('telegram', $this->dispatchRow('telegram'))->tries);
    }
}
