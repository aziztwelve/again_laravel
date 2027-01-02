<?php

namespace App\Http\Controllers\Api\Public\Order;

use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Order\OrderTopupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CloudPaymentsController extends Controller
{
    /**
     * Коды CloudPayments Widget, сгруппированные по способу оплаты заказа:
     * ключ — код `orders.payment_method`, значение — методы Widget, доступные
     * покупателю в виджете.
     *
     * В чекауте две опции: «Оплата картами РФ, TPay, СБП» (card_ru — виджет
     * показывает карты, T-Pay и СБП) и «Яндекс Пэй и Сплит» (обслуживается
     * YandexPayService). Коды отдельных методов CloudPayments оставлены для
     * неоплаченных заказов, оформленных до объединения опций.
     */
    public const WIDGET_METHODS = [
        'card_ru' => ['Card', 'TinkoffPay', 'Sbp'],
        'cloudpayments_tpay' => ['TinkoffPay'],
        'cloudpayments_sbp' => ['Sbp'],
        'cloudpayments_sberpay' => ['SberPay'],
        'cloudpayments_mirpay' => ['MirPay'],
    ];

    /** Все известные методы Widget — из них собирается restrictedPaymentMethods. */
    private const WIDGET_METHOD_CODES = ['Card', 'TinkoffPay', 'Sbp', 'SberPay', 'MirPay'];

    public function intent(string $viewToken): JsonResponse
    {
        if (! config('payment.providers.cloudpayment.enabled')) {
            return response()->json(['success' => false, 'message' => 'Онлайн-оплата временно недоступна.'], 503);
        }

        $order = Order::query()->where('view_token', $viewToken)->first();
        $allowedMethods = self::WIDGET_METHODS[$order?->payment_method ?? ''] ?? null;
        if (! $order || ! $order->canAcceptPayment() || ! $allowedMethods) {
            return response()->json(['success' => false, 'message' => 'Для этого заказа недоступна онлайн-оплата.'], 422);
        }

        // Доплата по оплаченному заказу: платим остаток, а не весь заказ.
        $kind = $order->nextPaymentKind();
        $amount = $order->amountToPay();
        if ($amount <= 0) {
            return response()->json(['success' => false, 'message' => 'Для заказа нет суммы к оплате.'], 422);
        }

        // CloudKassir формирует кассовый чек из receipt, переданного в Widget.
        // В цену строки кладём цену до скидки, а amount оставляем итогом строки:
        // так скидка не становится отдельной отрицательной товарной позицией.
        // Чек доплаты — одна строка на сумму остатка (временно, до решения бухгалтера по чекам доплат).
        $receipt = $kind === Payment::KIND_TOPUP
            ? $this->buildTopupReceipt($order, $amount)
            : $this->buildReceipt($order, $amount);

        $payment = Payment::create([
            'order_id' => $order->id,
            'provider' => 'cloudpayment',
            'kind' => $kind,
            'amount' => $amount,
            'currency' => 'RUB',
            'status' => Payment::STATUS_PENDING,
        ]);

        $email = trim((string) ($order->email ?: $order->client?->email));

        return response()->json([
            'success' => true,
            'payment' => [
                // Email плательщика и идентификатор клиента: по ним ищут транзакции в личном
                // кабинете CloudPayments. receiptEmail ниже нужен только для отправки чека.
                ...($email !== '' ? [
                    'accountId' => $email,
                    'userInfo' => ['accountId' => $email, 'email' => $email],
                ] : []),
                'publicTerminalId' => config('payment.providers.cloudpayment.public_id'),
                'amount' => $amount,
                'currency' => 'RUB',
                'description' => ($kind === Payment::KIND_TOPUP ? 'Доплата по заказу №' : 'Оплата заказа №').$order->order_number,
                // В кабинете CloudPayments это поле называется «Номер заказа»:
                // передаём номер заказа магазина, а платёж находим по metadata.payment_id.
                'externalId' => (string) $order->order_number,
                'paymentSchema' => 'Single',
                'culture' => 'ru-RU',
                // Widget показывает только способы, входящие в выбранную в
                // checkout группу (для card_ru — карты РФ, T-Pay и СБП).
                // Методы, не включённые в терминале CloudPayments, Widget
                // сообщит покупателю сам, платёж не будет создан.
                'restrictedPaymentMethods' => array_values(array_diff(
                    self::WIDGET_METHOD_CODES,
                    $allowedMethods,
                )),
                'metadata' => ['payment_id' => $payment->id, 'order_id' => $order->id],
                'receipt' => $receipt,
                'receiptEmail' => $email !== '' ? $email : null,
            ],
        ]);
    }

    public function check(Request $request): JsonResponse
    {
        if (! $this->isValidSignature($request)) {
            return response()->json(['code' => 13], 403);
        }

        $payment = $this->resolvePayment($request);
        // Доплата допустима, пока остаток не меньше суммы платежа; обычная оплата — пока заказ не оплачен.
        $acceptable = $payment && ($payment->isTopup()
            ? app(OrderTopupService::class)->stillOwed($payment)
            : $payment->order->canBePaid());
        if (! $payment || ! $this->matchesPayment($payment, $request) || ! $acceptable) {
            return response()->json(['code' => 12]);
        }

        return response()->json(['code' => 0]);
    }

    public function pay(Request $request): JsonResponse
    {
        if (! $this->isValidSignature($request)) {
            return response()->json(['code' => 13], 403);
        }

        $payment = $this->resolvePayment($request);
        if (! $payment || ! $this->matchesPayment($payment, $request)) {
            return response()->json(['code' => 13]);
        }

        if (! $payment->isCompleted()) {
            $payment->update([
                'status' => Payment::STATUS_COMPLETED,
                'provider_payment_id' => (string) $request->input('TransactionId'),
                'provider_data' => $request->all(),
                'error_message' => null,
            ]);

            if ($payment->isTopup()) {
                app(OrderTopupService::class)->paymentCompleted($payment->fresh());
            } else {
                $orderWasUnpaid = ! $payment->order->isPaid();
                if ($orderWasUnpaid) {
                    $payment->order->updatePaymentStatus(PaymentStatus::PAID, (string) $request->input('TransactionId'));
                }
            }
        }

        return response()->json(['code' => 0]);
    }

    public function fail(Request $request): JsonResponse
    {
        if (! $this->isValidSignature($request)) {
            return response()->json(['code' => 13], 403);
        }

        $payment = $this->resolvePayment($request);
        if (! $payment || ! $this->matchesPayment($payment, $request)) {
            return response()->json(['code' => 13]);
        }

        if (! $payment->isCompleted()) {
            $payment->update([
                'status' => Payment::STATUS_FAILED,
                'provider_payment_id' => (string) $request->input('TransactionId'),
                'provider_data' => $request->all(),
                'error_message' => (string) ($request->input('Reason') ?? $request->input('CardHolderMessage') ?? 'Платёж отклонён'),
            ]);

            if (! $payment->order->isPaid()) {
                $payment->order->updatePaymentStatus(PaymentStatus::FAILED);
            }
        }

        return response()->json(['code' => 0]);
    }

    /**
     * Уведомление о возврате (Refund), выполненном по нашей инициативе через
     * API/refundPayment() или через личный кабинет CloudPayments. Асинхронное
     * подтверждение факта возврата — на момент вызова refundPayment() ответ
     * API уже мог сообщить об успехе, здесь только фиксируем финальный статус
     * и связанные данные (RRN и т.д.) на случай сверки.
     *
     * Поиск платежа — по PaymentTransactionId (номер ОРИГИНАЛЬНОЙ транзакции
     * оплаты в CloudPayments), а не по метаданным/ExternalId, которые в
     * Refund-уведомлении не гарантированы.
     */
    public function refund(Request $request): JsonResponse
    {
        if (! $this->isValidSignature($request)) {
            return response()->json(['code' => 13], 403);
        }

        $originalTransactionId = (string) $request->input('PaymentTransactionId');
        $payment = Payment::where('provider', 'cloudpayment')
            ->where('provider_payment_id', $originalTransactionId)
            ->first();

        if (! $payment) {
            Log::warning('CloudPayments refund webhook: платёж не найден', [
                'payment_transaction_id' => $originalTransactionId,
                'invoice_id' => $request->input('InvoiceId'),
            ]);

            // Отвечаем 0, чтобы CloudPayments не повторял доставку уведомления
            // бесконечно — при отсутствии платежа повторные попытки не помогут.
            return response()->json(['code' => 0]);
        }

        // Возврат мог пройти из нашей админки (его уже записал ответ API) или в кабинете CloudPayments:
        // запись идемпотентна по номеру транзакции возврата, сумма берётся из уведомления.
        // Частичный возврат оставляет платёж «Оплачен», «Возвращён» ставится, когда вернулось всё.
        $refundTransactionId = (string) $request->input('TransactionId');
        $refundAmount = round((float) $request->input('Amount', $payment->amount), 2);
        if ($refundAmount > 0) {
            app(\App\Services\Payment\PaymentRefundService::class)->record(
                $payment,
                $refundAmount,
                \App\Models\PaymentRefund::SOURCE_WEBHOOK,
                $refundTransactionId !== '' ? 'cp-'.$refundTransactionId : null,
                null,
                null,
                ['refund_webhook' => $request->all()]
            );
        }

        return response()->json(['code' => 0]);
    }

    /**
     * Чек доплаты: одна строка на сумму остатка. Позиции заказа уже ушли в чеки прежних оплат.
     * Временное решение (Q6): вид чека доплаты (аванс или полный расчёт) уточняется у бухгалтера.
     *
     * @return array{items: array<int, array<string, float|int|string>>, email?: string, amounts: array<string, float>}
     */
    private function buildTopupReceipt(Order $order, float $amount): array
    {
        $receipt = [
            'items' => [[
                'label' => 'Доплата по заказу №'.($order->order_number ?? $order->id),
                'price' => $amount,
                'quantity' => 1,
                'amount' => $amount,
                'vat' => (int) config('payment.providers.cloudpayment.receipt_vat', 5),
            ]],
            'amounts' => ['electronic' => $amount],
        ];

        $email = $order->email ?? $order->client?->email;
        if (filled($email)) {
            $receipt['email'] = $email;
        }

        return $receipt;
    }

    private function isValidSignature(Request $request): bool
    {
        $secret = (string) config('payment.providers.cloudpayment.api_secret');
        $signature = $request->header('Content-HMAC') ?: $request->header('X-Content-HMAC');

        if ($secret === '' || ! is_string($signature)) {
            return false;
        }

        $calculated = base64_encode(hash_hmac('sha256', $request->getContent(), $secret, true));
        return hash_equals($calculated, $signature);
    }

    private function resolvePayment(Request $request): ?Payment
    {
        $paymentId = $this->paymentIdFromRequest($request);
        if ($paymentId) {
            return Payment::with('order')->find($paymentId);
        }

        // Запасной путь: в InvoiceId номер заказа магазина, а метаданных нет.
        $invoiceId = trim((string) ($request->input('ExternalId') ?? $request->input('InvoiceId') ?? ''));
        if ($invoiceId === '') {
            return null;
        }

        return Payment::with('order')
            ->where('provider', 'cloudpayment')
            ->whereHas('order', fn ($query) => $query->where('order_number', $invoiceId))
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Номер нашего платежа из уведомления. Виджет кладёт его в Data как
     * {"Metadata": {"payment_id": N}} (так он и приходит в вебхуках), поэтому
     * ищем и в плоском виде, и во вложенном. Старый формат InvoiceId
     * «payment-N» поддерживаем для платежей, начатых до смены номера заказа.
     */
    private function paymentIdFromRequest(Request $request): ?int
    {
        $metadata = $request->input('Data', $request->input('metadata', []));
        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true) ?: [];
        }

        if (is_array($metadata)) {
            $paymentId = $metadata['payment_id']
                ?? data_get($metadata, 'Metadata.payment_id')
                ?? data_get($metadata, 'metadata.payment_id');
            if (is_numeric($paymentId)) {
                return (int) $paymentId;
            }
        }

        $externalId = (string) ($request->input('ExternalId') ?? $request->input('InvoiceId') ?? '');

        return preg_match('/^payment-(\d+)$/', $externalId, $matches) ? (int) $matches[1] : null;
    }

    private function matchesPayment(Payment $payment, Request $request): bool
    {
        return $payment->provider === 'cloudpayment'
            && round((float) $request->input('Amount'), 2) === round((float) $payment->amount, 2)
            && strtoupper((string) $request->input('Currency', 'RUB')) === $payment->currency;
    }

    /**
     * Формирует данные CloudKassir для Widget.
     *
     * CloudPayments требует, чтобы сумма receipt.items совпадала с суммой
     * способов оплаты. При частичной оплате сертификатом разница передаётся
     * как зачёт аванса (advancePayment), а не как отрицательная строка.
     *
     * @return array{items: array<int, array<string, float|int|string>>, email?: string, amounts: array<string, float>}|null
     */
    private function buildReceipt(Order $order, float $paymentAmount): ?array
    {
        $order->loadMissing(['items.product']);
        $defaultVat = (int) config('payment.providers.cloudpayment.receipt_vat', 5);

        $prepaid = $order->hasGiftCard() ? ['method' => 1, 'object' => 10] : [];

        $items = $order->items
            ->map(function ($item) use ($defaultVat, $prepaid): array {
                $quantity = max(1, (int) $item->quantity);
                $amount = round((float) $item->price * $quantity, 2);
                $unitDiscount = max(0, round((float) ($item->discount ?? 0), 2));

                return [
                    'label' => Str::limit((string) ($item->product?->name ?? $item->legacy_name ?? 'Товар'), 128, ''),
                    // price — исходная цена одной единицы (discount хранится за штуку), amount — итог по
                    // строке после скидки. Такой формат рекомендует CloudPayments.
                    'price' => round((float) $item->price + $unitDiscount, 2),
                    'quantity' => $quantity,
                    'amount' => $amount,
                    'vat' => $item->product?->receiptVat() ?? $defaultVat,
                    // Признак способа расчёта (тег 1214) и предмета расчёта (тег 1212). Покупка сертификата —
                    // 3 «Аванс» и 10 «Платёж», заказ с оплатой сертификатом — 1 «Предоплата 100 %» и 10 «Платёж».
                    ...match (true) {
                        (bool) $item->product?->isGiftCertificate() => ['method' => 3, 'object' => 10],
                        default => $prepaid,
                    },
                ];
            })
            ->values();

        $deliveryCost = round((float) ($order->delivery_cost ?? 0), 2);
        if ($deliveryCost > 0) {
            $items->push([
                'label' => 'Доставка',
                'price' => $deliveryCost,
                'quantity' => 1,
                'amount' => $deliveryCost,
                'vat' => $defaultVat,
                ...$prepaid,
            ]);
        }

        $receiptTotal = round($items->sum('amount'), 2);
        if ($items->isEmpty() || $receiptTotal < $paymentAmount) {
            Log::warning('CloudPayments receipt was not attached: inconsistent order totals', [
                'order_id' => $order->id,
                'receipt_total' => $receiptTotal,
                'payment_amount' => $paymentAmount,
            ]);

            return null;
        }

        $amounts = ['electronic' => $paymentAmount];
        $nonElectronicAmount = round($receiptTotal - $paymentAmount, 2);
        if ($nonElectronicAmount > 0) {
            // Сертификат — зачёт полученного раньше аванса, в чеке строка «Предоплата (аванс)».
            $amounts[$order->hasGiftCard() ? 'advancePayment' : 'provision'] = $nonElectronicAmount;
        }

        $receipt = [
            'items' => $items->all(),
            'amounts' => $amounts,
        ];

        $email = $order->email ?? $order->client?->email;
        if (filled($email)) {
            $receipt['email'] = $email;
        }

        return $receipt;
    }
}
