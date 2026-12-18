<?php

namespace App\Console\Commands;

use App\Services\RedEnvelope\RedEnvelopeNotificationService;
use Illuminate\Console\Command;

/** Повторно отправляет письма «Красный конверт», которые не ушли из-за временного сбоя почты. Запускается планировщиком. */
class RetryRedEnvelopeLettersCommand extends Command
{
    protected $signature = 'red-envelope:retry-letters';

    protected $description = 'Повторная отправка писем «Красный конверт», которые не ушли (сбой почтового сервера)';

    public function handle(RedEnvelopeNotificationService $service): int
    {
        $result = $service->retryFailedLetters();

        if ($result['retried'] > 0 || $result['tasks'] > 0) {
            $this->info("Повторно отправлено писем: {$result['retried']}, задач менеджеру: {$result['tasks']}");
        }

        return self::SUCCESS;
    }
}
