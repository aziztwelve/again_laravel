<?php

namespace App\Services\Notifications\Jobs;

use App\Models\CartCommunication;
use App\Models\NotificationDispatch;
use App\Services\Notifications\NotificationConversationMirrorService;
use App\Services\Notifications\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Паузы (секунды) перед повторной отправкой письма, если почтовый сервер временно отказал (451 «try again later»).
     * Отказы единичные: у 114 из 116 неудач за две недели рядом удавалась другая отправка, так что хватает минуты.
     * Раньше письмо при отказе сразу помечалось failed и больше не отправлялось.
     */
    public const EMAIL_RETRY_DELAYS = [60, 300, 900, 3600];

    /** Число попыток очереди. Задаётся только письмам: у остальных каналов поведение прежнее. */
    public $tries;

    public function __construct(
        protected string $channel,
        protected string $recipientId,
        protected string $message,
        protected array $data = [],
    ) {
        if ($channel === 'email') {
            $this->tries = count(self::EMAIL_RETRY_DELAYS) + 1;
        }
    }

    public function handle(
        NotificationService $notificationService,
        NotificationConversationMirrorService $mirrorService
    ): void {
        if (($this->data['type'] ?? null) === 'abandoned_cart') {
            $communication = CartCommunication::find($this->data['cart_communication_id'] ?? 0);
            if ($communication && in_array($communication->status, ['sent', 'skipped'], true)) {
                return;
            }
            $cart = $communication?->cart;
            $automatic = $communication?->type === 'trigger';
            $settings = app(\App\Services\Cart\CartRecoverySettings::class)->read();
            if (! $communication || ! $cart || ! $cart->client_id
                || (! ($this->data['cart_personal_message'] ?? false) && ($cart->status === 'ordered' || ! $cart->items()->exists()))
                || ($automatic && (! $cart->items()->exists() || ! $cart->abandoned_at
                    || (int) $communication->cycle !== (int) $cart->recovery_cycle
                    || ! config('abandoned_cart.enabled', true) || ! $settings['enabled']
                    || ! ($settings['channels'][$this->channel] ?? false)))) {
                $this->updateCartCommunication('skipped');
                return;
            }
        }
        if (($this->data['type'] ?? null) === 'abandoned_order'
            && ! app(\App\Services\Notifications\AbandonedOrderService::class)
                ->isEligible(\App\Models\Order::find($this->data['order_id'] ?? 0))) {
            $this->updateNotificationDispatch('skipped');
            return;
        }

        try {
            $success = $notificationService->sendViaChannel(
                $this->channel,
                $this->recipientId,
                $this->message,
                $this->data
            );

            if (! $success) {
                Log::warning("SendNotificationJob: Failed to send via {$this->channel}", [
                    'recipient_id' => $this->recipientId,
                ]);
                if ($this->retryEmailLater()) {
                    return;
                }
                $this->updateCartCommunication('failed');
                $this->updateNotificationDispatch('failed');
            } else {
                $mirrorService->mirror($this->data, $this->message);
                $this->updateCartCommunication('sent');
                $this->updateNotificationDispatch('sent');
            }

        } catch (\Exception $e) {
            Log::error('SendNotificationJob: Exception', [
                'channel' => $this->channel,
                'error' => $e->getMessage(),
            ]);

            // Повторить попытку если не удалось
            $this->release(60); // через 1 минуту
        }
    }

    /**
     * Письмо не ушло: откладываем новую попытку, пока не кончатся паузы из EMAIL_RETRY_DELAYS. Только для письма
     * в настоящей очереди (при синхронном запуске отложить нечем, там прежнее поведение). Запись об отправке остаётся
     * в очереди, и только после последней неудачи станет failed.
     */
    private function retryEmailLater(): bool
    {
        if ($this->channel !== 'email' || ! $this->job || $this->job instanceof SyncJob) {
            return false;
        }

        $attempt = $this->attempts();
        if ($attempt > count(self::EMAIL_RETRY_DELAYS)) {
            return false;
        }

        $delay = self::EMAIL_RETRY_DELAYS[$attempt - 1];
        Log::info('SendNotificationJob: email will be retried', [
            'recipient_id' => $this->recipientId,
            'attempt' => $attempt,
            'retry_in_seconds' => $delay,
        ]);
        $this->updateNotificationDispatch('queued');
        $this->release($delay);

        return true;
    }

    public function failed(\Exception $exception): void
    {
        $this->updateCartCommunication('failed');
        $this->updateNotificationDispatch('failed');
        Log::error('SendNotificationJob: Job failed permanently', [
            'channel' => $this->channel,
            'error' => $exception->getMessage(),
        ]);
    }

    private function updateCartCommunication(string $status): void
    {
        $id = $this->data['cart_communication_id'] ?? null;
        if (! $id) {
            return;
        }

        CartCommunication::whereKey($id)->update([
            'status' => $status,
            'sent_at' => $status === 'sent' ? now() : null,
        ]);
    }

    private function updateNotificationDispatch(string $status): void
    {
        $id = $this->data['notification_dispatch_id'] ?? null;
        if ($id) {
            NotificationDispatch::whereKey($id)->update(['status' => $status, 'sent_at' => $status === 'sent' ? now() : null]);
        }
    }
}
