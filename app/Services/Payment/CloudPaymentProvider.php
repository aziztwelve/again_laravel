<?php

namespace App\Services\Payment;

use App\DTOs\PaymentDTO;
use App\Models\Payment;
use App\Models\PaymentRefund;

class CloudPaymentProvider extends AbstractPaymentProvider
{
    public static function getProviderCode(): string
    {
        return 'cloudpayment';
    }

    public function initializePayment(PaymentDTO $paymentDTO): array
    {
        $payment = $this->createPayment($paymentDTO);

        return [
            'payment_id' => $payment->id,
            'public_id' => $this->config['public_id'],
            'amount' => $paymentDTO->amount,
            'currency' => $paymentDTO->currency,
            'description' => $paymentDTO->description,
            'invoice_id' => $payment->id,
            'account_id' => $paymentDTO->customer['email'],
            'data' => [
                'cloudPayments' => [
                    'recurrent' => [
                        'interval' => 'Month',
                        'period' => 1
                    ]
                ]
            ]
        ];
    }

    public function processPayment(array $data): Payment
    {
        $payment = Payment::findOrFail($data['InvoiceId']);

        if ($data['Success']) {
            $payment->update([
                'status' => Payment::STATUS_COMPLETED,
                'provider_payment_id' => $data['TransactionId'],
                'provider_data' => $data
            ]);

            if ($this->receiptGenerator) {
                $receipt = $this->receiptGenerator->generateReceipt($payment);
                $this->receiptGenerator->sendReceipt($receipt);
            }
        } else {
            $payment->update([
                'status' => Payment::STATUS_FAILED,
                'error_message' => $data['Message'] ?? 'Payment failed'
            ]);
        }

        return $payment;
    }

    public function checkPaymentStatus(Payment $payment): string
    {
        $response = $this->makeRequest(
            'post',
            $this->config['api_url'] . '/payments/find',
            ['InvoiceId' => $payment->id],
            [
                'Authorization' => 'Basic ' . base64_encode(
                    $this->config['public_id'] . ':' . $this->config['api_secret']
                )
            ]
        );

        return $response['Success'] ? Payment::STATUS_COMPLETED : Payment::STATUS_FAILED;
    }

    /**
     * Возврат через API. Ответ «принято» итогом не считается: у СБП возврат асинхронный и банк может отказать позже
     * (заказ 40698, 2026-12-04), а у карт в ответе тоже стоит «Created». Поэтому запись создаётся «в обработке», сразу
     * проверяется у CloudPayments, а то, что ещё не подтвердилось, добивает расписание (cloudpayments:sync-refunds).
     *
     * @return bool false — CloudPayments или банк отказали; запись об отказе остаётся с причиной
     */
    public function refundPayment(Payment $payment, ?float $amount = null): bool
    {
        // Без суммы возвращаем всё, что ещё не возвращено. Частичный возврат оставляет платёж «Оплачен».
        $amount = round($amount ?? $payment->refundableAmount(), 2);
        if ($amount < 0.01) {
            return false;
        }

        $response = $this->makeRequest(
            'post',
            $this->config['api_url'] . '/payments/refund',
            [
                'TransactionId' => $payment->provider_payment_id,
                'Amount' => $amount,
            ],
            [
                'Authorization' => 'Basic ' . base64_encode(
                    $this->config['public_id'] . ':' . $this->config['api_secret']
                ),
                // Повтор того же запроса (обрыв связи, двойной клик) CloudPayments не исполнит второй раз.
                // Номер попытки — число записей возврата по платежу: после отказа банка новая попытка получает новый ключ.
                'X-Request-ID' => 'refund-' . $payment->id . '-' . $payment->refunds()->count() . '-' . (int) round($amount * 100),
            ]
        );

        if (! ($response['Success'] ?? false)) {
            return false;
        }

        $service = app(PaymentRefundService::class);
        $refundTransactionId = data_get($response, 'Model.TransactionId');

        // Без номера транзакции возврата проверять нечего: записываем как раньше.
        if (! $refundTransactionId) {
            $service->record($payment, $amount, PaymentRefund::SOURCE_API, null, null, null, ['refund' => $response]);

            return true;
        }

        $refund = $service->record(
            $payment,
            $amount,
            PaymentRefund::SOURCE_API,
            'cp-' . $refundTransactionId,
            null,
            null,
            ['refund' => $response],
            PaymentRefund::STATUS_PENDING
        );

        // Менеджер ждёт ответа на экране: отказ, пришедший сразу, ему покажем сразу, без задачи.
        return $service->syncRefund($refund, false) !== PaymentRefund::STATUS_DECLINED;
    }

    /**
     * Итог возврата у CloudPayments по номеру транзакции возврата.
     * Для отклонённого возврата `Success` в ответе false, но `Model` есть, поэтому судим по Model.Status.
     *
     * @return array{status: string, reason: ?string} completed | declined | pending | unknown
     */
    public function refundStatus(string|int $transactionId): array
    {
        $response = $this->makeRequest(
            'post',
            $this->config['api_url'] . '/payments/get',
            ['TransactionId' => (int) $transactionId],
            ['Authorization' => 'Basic ' . base64_encode($this->config['public_id'] . ':' . $this->config['api_secret'])]
        );

        $model = (array) ($response['Model'] ?? []);
        if ($model === [] || ! isset($model['Status'])) {
            return ['status' => 'unknown', 'reason' => $response['Message'] ?? null];
        }

        $reason = trim(($model['CardHolderMessage'] ?? '') . (filled($model['Reason'] ?? null) ? ' (' . $model['Reason'] . ')' : ''));

        return [
            'status' => match ((string) $model['Status']) {
                'Completed' => 'completed',
                'Declined', 'Cancelled' => 'declined',
                default => 'pending',
            },
            'reason' => $reason !== '' ? $reason : null,
        ];
    }
}
