<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\DeliveryServiceSetting;
use App\Models\Order;
use App\Models\PochtaBatch;
use App\Models\PochtaHiddenOrder;
use App\Models\PochtaShipment;
use App\Services\Delivery\Pochta\PochtaShipmentException;
use App\Services\Delivery\Pochta\PochtaShipmentService;
use App\Services\Delivery\PochtaDeliveryService;
use App\Services\Order\OrderAuthorizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * Отправления Почты России в админке: карточка заказа и страница «Почта России» (заказы к отправке, партии, документы).
 * Вся логика — в PochtaShipmentService; здесь доступ, проверка полей и ответы.
 */
class PochtaShipmentController extends Controller
{
    /** Заказы без отправления, которые уже не нужно отправлять. */
    private const SKIPPED_STATUSES = [
        OrderStatus::CANCELLED, OrderStatus::DELIVERED, OrderStatus::SHIPPED, OrderStatus::PRODUCT_RETURN, OrderStatus::RETURN_PAYMENT,
    ];

    public function __construct(
        private PochtaShipmentService $service,
        private OrderAuthorizationService $authorization,
    ) {
    }

    // ------------------------------------------------------------------ карточка заказа

    /** Состояние отправления заказа и черновик для формы «Создать отправление». */
    public function show(Request $request, Order $order): JsonResponse
    {
        if (! $this->authorization->canView($request->user(), $order)) {
            return $this->error('Доступ запрещён', 403);
        }

        $isPochta = $this->service->isPochtaOrder($order);
        $shipment = PochtaShipment::query()->active()->where('order_id', $order->id)->first();

        return $this->ok('', [
            'is_pochta' => $isPochta,
            'shipment' => $shipment ? $this->shipmentRow($shipment) : null,
            'draft' => $isPochta && ! $shipment ? $this->service->draft($order) : null,
            'blocker' => $isPochta ? $this->service->blocker($order) : null,
        ]);
    }

    /** «Проверить адрес»: Почта разбирает адрес на части и находит индекс. Ничего не создаёт. */
    public function checkAddress(Request $request, Order $order, PochtaDeliveryService $delivery): JsonResponse
    {
        if (! $this->authorization->canView($request->user(), $order)) {
            return $this->error('Доступ запрещён', 403);
        }

        $data = $request->validate(['city' => 'nullable|string|max:255', 'address' => 'required|string|max:500']);

        try {
            return $this->ok('', ['parsed' => $delivery->parseAddress((string) ($data['city'] ?? ''), $data['address'])]);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 502);
        }
    }

    /** Почтоматы рядом с адресом получателя: менеджер выбирает один для типа отправления «Постамат». */
    public function postamats(Request $request, Order $order, PochtaDeliveryService $delivery): JsonResponse
    {
        if (! $this->authorization->canView($request->user(), $order)) {
            return $this->error('Доступ запрещён', 403);
        }

        $data = $request->validate(['near' => 'required|string|max:500']);

        try {
            return $this->ok('', ['postamats' => $delivery->postamats($data['near'])]);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 502);
        }
    }

    /** Создаёт отправление в «Новых» кабинета Почты. Обратимо, пока отправление не в партии. */
    public function store(Request $request, Order $order): JsonResponse
    {
        if (! $this->authorization->canView($request->user(), $order) || ! $this->authorization->canUpdate($request->user())) {
            return $this->error('Доступ запрещён', 403);
        }

        $input = $request->validate([
            'mail_type' => 'required|string|max:50',
            'mass' => 'required|integer|min:1|max:100000',
            'declared_value' => 'nullable|numeric|min:0|max:100000000',
            'dimension_type' => 'nullable|string|in:S,M,L,XL',
            'options' => 'nullable|array|max:10',
            'options.*' => 'string|in:'.implode(',', array_keys(PochtaDeliveryService::OPTION_FIELDS)),
            'recipient' => 'required|array',
            'recipient.*' => 'nullable|string|max:150',
            'address' => 'required|array',
            'address.*' => 'nullable|string|max:255',
            'customs' => 'nullable|array',
            'customs.entries_type' => 'nullable|string|max:30',
            'customs.entries' => 'nullable|array|max:100',
            'customs.entries.*.description' => 'nullable|string|max:255',
            'customs.entries.*.tnved_code' => 'nullable|string|max:20',
            'customs.entries.*.country_code' => 'nullable|string|max:2',
            'customs.entries.*.amount' => 'nullable|integer|min:0|max:100000',
            'customs.entries.*.weight' => 'nullable|integer|min:0|max:100000',
            'customs.entries.*.value' => 'nullable|numeric|min:0|max:100000000',
        ]);

        return $this->guard(function () use ($order, $input, $request) {
            ['shipment' => $shipment, 'adopted' => $adopted] = $this->service->create($order, $input, $request->user()?->id);

            return $this->ok(
                $adopted
                    ? 'Отправление уже было в «Новых» кабинета Почты: привязано к заказу, второе не создавалось.'
                    : 'Отправление создано в Почте России. Пока оно в «Новых», его можно удалить.',
                ['shipment' => $this->shipmentRow($shipment)],
                201,
            );
        });
    }

    /** Удаляет отправление из «Новых» кабинета Почты. После формирования партии нельзя. */
    public function destroy(Request $request, Order $order): JsonResponse
    {
        if (! $this->authorization->canView($request->user(), $order) || ! $this->authorization->canUpdate($request->user())) {
            return $this->error('Доступ запрещён', 403);
        }

        $shipment = PochtaShipment::query()->active()->where('order_id', $order->id)->first();
        if (! $shipment) {
            return $this->error('Для заказа нет отправления в Почте.', 404);
        }

        return $this->guard(function () use ($shipment) {
            $this->service->delete($shipment);

            return $this->ok('Отправление удалено из Почты России.');
        });
    }

    /** Ярлык заказа (Ф7п или Е-1) в PDF. */
    public function forms(Request $request, Order $order): Response|JsonResponse
    {
        if (! $this->authorization->canView($request->user(), $order)) {
            return $this->error('Доступ запрещён', 403);
        }

        $shipment = PochtaShipment::query()->active()->where('order_id', $order->id)->first();
        if (! $shipment) {
            return $this->error('Для заказа нет отправления в Почте.', 404);
        }

        return $this->guard(fn () => $this->file($this->service->shipmentForms($shipment, $request->query('sending_date'))));
    }

    // ------------------------------------------------------------------ страница «Почта России»

    /** Вкладки «Заказы» (pending), «Отправлено» (shipped) и «Удалённые» (deleted). */
    public function index(Request $request): JsonResponse
    {
        if (! $this->authorization->canUpdate($request->user())) {
            return $this->error('Доступ запрещён', 403);
        }

        return match ($request->query('tab')) {
            'shipped' => $this->shippedList(),
            'deleted' => $this->deletedList(),
            'statuses' => $this->statusList((string) $request->query('status', ''), trim((string) $request->query('q', ''))),
            default => $this->pendingList((int) $request->query('days', 60), trim((string) $request->query('q', ''))),
        };
    }

    /**
     * «Заказы» — как в модуле отправки InSales: строка на заказ с черновиком отправления (вид, вес, ценность,
     * получатель, адрес), который менеджер правит прямо в таблице и создаёт кнопкой «Создать отправление».
     */
    private function pendingList(int $days, string $search = ''): JsonResponse
    {
        $days = max(1, min($days, 365));
        $codes = PochtaDeliveryService::METHOD_CODES;
        $withShipment = PochtaShipment::query()->active()->select('order_id');
        $hidden = PochtaHiddenOrder::query()->select('order_id');

        $orders = Order::query()
            ->whereHas('deliveryMethod', fn ($query) => $query->whereIn('code', $codes))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('order_number', 'like', '%'.$search.'%')
                ->orWhere('id', ctype_digit($search) ? (int) $search : 0)))
            ->where(function ($query) use ($days, $withShipment, $hidden) {
                // Отправление в «Новых» показываем всегда, остальные — оплаченные заказы, которые ещё не отправлены.
                $query->whereIn('id', PochtaShipment::query()->where('state', PochtaShipment::CREATED)->select('order_id'))
                    ->orWhere(fn ($query) => $query
                        ->where('payment_status', PaymentStatus::PAID->value)
                        ->whereNotIn('status', array_map(fn (OrderStatus $status) => $status->value, self::SKIPPED_STATUSES))
                        ->where('created_at', '>=', now()->subDays($days))
                        ->whereNotIn('id', $withShipment)
                        ->whereNotIn('id', $hidden));
            })
            ->with(['deliveryMethod', 'address', 'items.product', 'items.variant', 'client.profile'])
            ->orderByDesc('id')
            ->paginate(50);

        $shipments = PochtaShipment::query()->active()->whereIn('order_id', $orders->pluck('id'))->get()->keyBy('order_id');

        $rows = $orders->getCollection()->map(function (Order $order) use ($shipments) {
            $shipment = $shipments->get($order->id);
            $parcel = $shipment ? null : $this->service->estimate($order);
            $paid = $order->isPaid();

            return [
                'order_id' => $order->id,
                'order_number' => $order->order_number ?: $order->id,
                'status' => $order->status?->value,
                'status_label' => $order->status?->label(),
                'recipient' => trim(implode(' ', array_filter([$order->address?->recipient_last_name, $order->address?->recipient_first_name]))),
                'country' => $order->address?->country,
                'city' => $order->address?->city,
                'address' => $order->address?->address,
                'method_name' => $order->deliveryMethod?->name,
                'international' => str_starts_with((string) $order->deliveryMethod?->code, 'international'),
                'mass' => $shipment?->mass ?? $parcel['mass'],
                'declared_value' => $shipment ? $shipment->declared_value / 100 : round($parcel['declared'] / 100, 2),
                'shipment' => $shipment ? $this->shipmentRow($shipment) : null,
                'phone' => $order->address?->recipient_phone,
                'total' => (float) $order->total_amount,
                // «Цена в корзине» — сколько клиент заплатил за доставку, рядом с тарифом Почты.
                'delivery_cost' => (float) $order->delivery_cost,
                'payment_label' => $paid ? 'Оплачено' : 'Не оплачено',
                'items' => $order->items->map(fn ($item) => [
                    'name' => $item->product?->name ?? $item->legacy_name ?? 'Товар',
                    'quantity' => (int) $item->quantity,
                    'price' => (float) $item->price,
                    'is_gift' => (bool) $item->is_gift,
                ])->values(),
                // Черновик для правки в строке; у созданного отправления данные уже в Почте.
                'draft' => $shipment ? null : $this->service->draft($order),
            ];
        })->values();

        // Точка сдачи одна на кабинет: нужна и в строках уже созданных отправлений, у которых черновика нет.
        try {
            $point = $this->service->shippingPoint();
        } catch (\Throwable) {
            $point = null;
        }

        return $this->ok('', ['rows' => $rows, 'meta' => $this->meta($orders), 'shipping_point' => $point]);
    }

    /** «Убрать из списка»: лишний заказ (отправлен вручную, не нужен) не мешает в «Заказах». Сам заказ не меняется. */
    public function hide(Request $request): JsonResponse
    {
        if (! $this->authorization->canUpdate($request->user())) {
            return $this->error('Доступ запрещён', 403);
        }
        $data = $request->validate(['order_ids' => 'required|array|min:1|max:200', 'order_ids.*' => 'integer']);

        $withShipment = PochtaShipment::query()->active()->whereIn('order_id', $data['order_ids'])->pluck('order_id')->all();
        $orders = Order::query()
            ->whereIn('id', $data['order_ids'])
            ->whereHas('deliveryMethod', fn ($query) => $query->whereIn('code', PochtaDeliveryService::METHOD_CODES))
            ->pluck('id')
            ->diff($withShipment);

        foreach ($orders as $orderId) {
            PochtaHiddenOrder::query()->firstOrCreate(['order_id' => $orderId], ['hidden_by' => $request->user()?->id]);
        }

        $skipped = count(array_unique($data['order_ids'])) - $orders->count();

        return $this->ok(
            sprintf('Убрано из списка: %d.', $orders->count()).($skipped ? sprintf(' Пропущено: %d (есть отправление в Почте или другой способ доставки).', $skipped) : ''),
            ['hidden' => $orders->values()],
        );
    }

    public function unhide(Request $request, Order $order): JsonResponse
    {
        if (! $this->authorization->canUpdate($request->user())) {
            return $this->error('Доступ запрещён', 403);
        }
        PochtaHiddenOrder::query()->where('order_id', $order->id)->delete();

        return $this->ok('Заказ возвращён в список.');
    }

    /** «Удалённые»: убранные из списка заказы и отправления, удалённые из «Новых» кабинета Почты. */
    private function deletedList(): JsonResponse
    {
        $shipments = PochtaShipment::query()
            ->where('state', PochtaShipment::DELETED)
            ->with('order.address')
            ->orderByDesc('updated_at')
            ->paginate(50);

        $rows = $shipments->getCollection()->map(fn (PochtaShipment $shipment) => $this->shipmentRow($shipment) + [
            'order_number' => $shipment->order?->order_number ?: $shipment->order_id,
            'recipient' => trim(implode(' ', array_filter([$shipment->order?->address?->recipient_last_name, $shipment->order?->address?->recipient_first_name]))),
            'country' => $shipment->order?->address?->country,
            'city' => $shipment->order?->address?->city,
            'deleted_at' => $shipment->updated_at?->toIso8601String(),
        ])->values();

        $hidden = PochtaHiddenOrder::query()->with('order.address')->latest('id')->limit(200)->get()
            ->map(fn (PochtaHiddenOrder $row) => [
                'order_id' => $row->order_id,
                'order_number' => $row->order?->order_number ?: $row->order_id,
                'recipient' => trim(implode(' ', array_filter([$row->order?->address?->recipient_last_name, $row->order?->address?->recipient_first_name]))),
                'country' => $row->order?->address?->country,
                'city' => $row->order?->address?->city,
                'status_label' => $row->order?->status?->label(),
                'hidden_at' => $row->created_at?->toIso8601String(),
            ])->values();

        return $this->ok('', ['rows' => $rows, 'meta' => $this->meta($shipments), 'hidden' => $hidden]);
    }

    /** «Тариф и срок» строки: считается по правкам менеджера, ничего не создаёт. */
    public function tariff(Request $request, Order $order): JsonResponse
    {
        if (! $this->authorization->canView($request->user(), $order)) {
            return $this->error('Доступ запрещён', 403);
        }

        $input = $request->validate([
            'mail_type' => 'required|string|max:50',
            'mass' => 'required|integer|min:1|max:100000',
            'declared_value' => 'nullable|numeric|min:0|max:100000000',
            'index' => 'nullable|string|max:20',
            'country_code' => 'nullable|string|max:2',
            'options' => 'nullable|array|max:10',
            'options.*' => 'string|in:'.implode(',', array_keys(PochtaDeliveryService::OPTION_FIELDS)),
        ]);

        try {
            $tariff = $this->service->quote($order, $input);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 502);
        }

        return $this->ok('', ['tariff' => $tariff ? ['price' => $tariff['price'], 'period' => $tariff['period']] : null]);
    }

    /** «Отправления»: статусы Почты теми же разделами, что в её кабинете. */
    private function statusList(string $status, string $search): JsonResponse
    {
        $counts = PochtaShipment::query()->active()->selectRaw('post_status, count(*) as total')->groupBy('post_status')->pluck('total', 'post_status');
        $shipments = PochtaShipment::query()->active()
            ->when(isset(PochtaShipment::POST_STATUSES[$status]), fn ($query) => $query->where('post_status', $status))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('order_num', 'like', '%'.$search.'%')->orWhere('barcode', 'like', '%'.$search.'%')))
            ->with('order.address')->orderByDesc('id')->paginate(50);

        $rows = $shipments->getCollection()->map(fn (PochtaShipment $shipment) => $this->shipmentRow($shipment) + [
            'order_number' => $shipment->order?->order_number ?: $shipment->order_id,
            'order_status' => $shipment->order?->status?->label(),
            'recipient' => trim(implode(' ', array_filter([$shipment->order?->address?->recipient_last_name, $shipment->order?->address?->recipient_first_name]))),
            'country' => $shipment->order?->address?->country,
            'city' => $shipment->order?->address?->city,
        ])->values();

        return $this->ok('', [
            'rows' => $rows,
            'meta' => $this->meta($shipments),
            'statuses' => collect(PochtaShipment::POST_STATUSES)->map(fn (string $label, string $code) => ['code' => $code, 'label' => $label, 'count' => (int) ($counts[$code] ?? 0)])->values(),
        ]);
    }

    /** «Обновить статусы»: спрашивает Почту сейчас, не дожидаясь расписания. */
    public function syncStatuses(Request $request): JsonResponse
    {
        if (! $this->authorization->canUpdate($request->user())) {
            return $this->error('Доступ запрещён', 403);
        }
        $adopted = $this->service->adoptFromCabinet(limit: 30);
        $result = $this->service->syncShipments(40, true);

        return $this->ok(sprintf('Проверено: %d, изменилось: %d.', $result['checked'], $result['changed']).($adopted ? " Найдено в кабинете Почты: {$adopted}." : ''), $result + ['adopted' => $adopted]);
    }

    /** Цена и срок Почты для покупателя на сайте. */
    public function settings(Request $request, PochtaDeliveryService $delivery): JsonResponse
    {
        if (! $this->authorization->canUpdate($request->user())) {
            return $this->error('Доступ запрещён', 403);
        }

        return $this->ok('', ['settings' => $delivery->checkoutSettings()]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        if (! $this->authorization->canUpdate($request->user())) {
            return $this->error('Доступ запрещён', 403);
        }
        $data = $request->validate(['extra_days' => 'required|integer|min:0|max:30', 'vat_percent' => 'required|numeric|min:0|max:50']);

        $row = DeliveryServiceSetting::query()->firstOrNew(['service_name' => 'pochta']);
        $row->settings = array_replace_recursive((array) ($row->settings ?? []), ['checkout' => ['extra_days' => (int) $data['extra_days'], 'vat_percent' => (float) $data['vat_percent']]]);
        $row->save();

        return $this->ok('Настройки сохранены.', ['settings' => (new PochtaDeliveryService())->checkoutSettings()]);
    }

    private function shippedList(): JsonResponse
    {
        $shipments = PochtaShipment::query()
            ->whereIn('state', [PochtaShipment::IN_BATCH, PochtaShipment::SHIPPED])
            ->with(['order.address', 'batch'])
            ->orderByDesc('id')
            ->paginate(50);

        $rows = $shipments->getCollection()->map(fn (PochtaShipment $shipment) => $this->shipmentRow($shipment) + [
            'order_number' => $shipment->order?->order_number ?: $shipment->order_id,
            'recipient' => trim(implode(' ', array_filter([$shipment->order?->address?->recipient_last_name, $shipment->order?->address?->recipient_first_name]))),
            'country' => $shipment->order?->address?->country,
            'city' => $shipment->order?->address?->city,
            'batch_status' => $shipment->batch?->status,
        ])->values();

        return $this->ok('', ['rows' => $rows, 'meta' => $this->meta($shipments)]);
    }

    /** Вкладка «Партии». */
    public function batches(Request $request): JsonResponse
    {
        if (! $this->authorization->canUpdate($request->user())) {
            return $this->error('Доступ запрещён', 403);
        }

        $batches = PochtaBatch::query()->with(['shipments.order'])->orderByDesc('id')->paginate(30);

        return $this->ok('', [
            'rows' => $batches->getCollection()->map(fn (PochtaBatch $batch) => $this->batchRow($batch))->values(),
            'meta' => $this->meta($batches),
        ]);
    }

    /** Собирает партию из выбранных отправлений. Почта партию не отменяет, поэтому нужно явное подтверждение. */
    public function createBatch(Request $request): JsonResponse
    {
        if (! $this->authorization->canUpdate($request->user())) {
            return $this->error('Доступ запрещён', 403);
        }

        $data = $request->validate([
            'shipment_ids' => 'required|array|min:1|max:200',
            'shipment_ids.*' => 'integer',
            'sending_date' => 'nullable|date',
            'confirm' => 'accepted',
        ]);

        return $this->guard(function () use ($data, $request) {
            $result = $this->service->createBatch($data['shipment_ids'], $data['sending_date'] ?? null, $request->user()?->id);

            return $this->ok(
                sprintf('Партий сформировано: %d, заказов в них: %d.', count($result['batches']), $result['moved']),
                ['batches' => array_map(fn (PochtaBatch $batch) => $this->batchRow($batch->load('shipments.order')), $result['batches']), 'errors' => $result['errors']],
                201,
            );
        });
    }

    public function sendingDate(Request $request, PochtaBatch $batch): JsonResponse
    {
        if (! $this->authorization->canUpdate($request->user())) {
            return $this->error('Доступ запрещён', 403);
        }
        $data = $request->validate(['sending_date' => 'required|date']);

        return $this->guard(fn () => $this->ok('Дата сдачи изменена.', ['batch' => $this->batchRow($this->service->changeSendingDate($batch, $data['sending_date'])->load('shipments.order'))]));
    }

    /** «Обновить»: статус партии из Почты; принятая партия даёт заказам трек и «Отгружен». */
    public function refresh(Request $request, PochtaBatch $batch): JsonResponse
    {
        if (! $this->authorization->canUpdate($request->user())) {
            return $this->error('Доступ запрещён', 403);
        }

        return $this->guard(function () use ($batch) {
            $batch = $this->service->syncBatch($batch)->load('shipments.order');

            return $this->ok($batch->last_error ?: 'Партия обновлена.', ['batch' => $this->batchRow($batch)]);
        });
    }

    /** Электронная Ф103: Почта письмом отправляет её в отделение. Только с подтверждением. */
    public function checkin(Request $request, PochtaBatch $batch): JsonResponse
    {
        if (! $this->authorization->canUpdate($request->user())) {
            return $this->error('Доступ запрещён', 403);
        }
        $request->validate(['confirm' => 'accepted']);

        return $this->guard(fn () => $this->ok('Электронная Ф103 отправлена в отделение.', ['batch' => $this->batchRow($this->service->checkin($batch)->load('shipments.order'))]));
    }

    /** «Вернуть в Новые»: заказы партии снова в «Новых» Почты, их можно удалить или собрать в партию заново. */
    public function returnToBacklog(Request $request, PochtaBatch $batch): JsonResponse
    {
        if (! $this->authorization->canUpdate($request->user())) {
            return $this->error('Доступ запрещён', 403);
        }
        $request->validate(['confirm' => 'accepted']);

        return $this->guard(function () use ($batch) {
            $result = $this->service->returnToBacklog($batch);

            return $this->ok(
                trim(sprintf('Вернули в «Новые»: %d. %s', $result['returned'], $result['batch'] ? '' : 'Пустую партию Почта удалила.')),
                ['batch' => $result['batch'] ? $this->batchRow($result['batch']->load('shipments.order')) : null, 'errors' => $result['errors']],
            );
        });
    }

    public function f103(Request $request, PochtaBatch $batch): Response|JsonResponse
    {
        if (! $this->authorization->canUpdate($request->user())) {
            return $this->error('Доступ запрещён', 403);
        }

        return $this->guard(fn () => $this->file($this->service->batchF103($batch)));
    }

    public function package(Request $request, PochtaBatch $batch): Response|JsonResponse
    {
        if (! $this->authorization->canUpdate($request->user())) {
            return $this->error('Доступ запрещён', 403);
        }

        return $this->guard(fn () => $this->file($this->service->batchPackage($batch)));
    }

    // ------------------------------------------------------------------ ответы

    /** @return array<string, mixed> */
    private function shipmentRow(PochtaShipment $shipment): array
    {
        return [
            'id' => $shipment->id,
            'order_id' => $shipment->order_id,
            'order_num' => $shipment->order_num,
            'state' => $shipment->state,
            'post_status' => $shipment->post_status,
            'post_status_label' => $shipment->postStatusLabel(),
            'post_operation' => $shipment->post_operation,
            'post_operation_at' => $shipment->post_operation_at?->toIso8601String(),
            'tracked_at' => $shipment->tracked_at?->toIso8601String(),
            'barcode' => $shipment->barcode,
            'batch_name' => $shipment->batch_name,
            'mail_type' => $shipment->mail_type,
            'type_name' => $this->typeName($shipment->mail_type, $shipment->mail_category, $shipment),
            'mail_category' => $shipment->mail_category,
            'mass' => $shipment->mass,
            'declared_value' => $shipment->declared_value / 100,
            'deletable' => $shipment->isDeletable(),
            'last_error' => $shipment->last_error,
            'created_at' => $shipment->created_at?->toIso8601String(),
            'shipped_at' => $shipment->shipped_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function batchRow(PochtaBatch $batch): array
    {
        return [
            'id' => $batch->id,
            'name' => $batch->name,
            'status' => $batch->status,
            'sending_date' => $batch->sending_date?->toDateString(),
            'mail_type' => $batch->mail_type,
            'type_name' => $this->typeName($batch->mail_type, $batch->mail_category, $batch->shipments->first()),
            'mail_category' => $batch->mail_category,
            'shipments_count' => $batch->shipments_count,
            'f103_sent_at' => $batch->f103_sent_at?->toIso8601String(),
            'synced_at' => $batch->synced_at?->toIso8601String(),
            'last_error' => $batch->last_error,
            'handed_over' => $batch->isHandedOver(),
            'returnable' => $batch->status === 'CREATED' && $batch->shipments->contains(fn (PochtaShipment $shipment) => $shipment->state === PochtaShipment::IN_BATCH),
            'shipments' => $batch->shipments->map(fn (PochtaShipment $shipment) => [
                'order_id' => $shipment->order_id,
                'order_number' => $shipment->order?->order_number ?: $shipment->order_id,
                'barcode' => $shipment->barcode,
                'state' => $shipment->state,
                'post_status' => $shipment->post_status,
                'post_status_label' => $shipment->postStatusLabel(),
                'post_operation' => $shipment->post_operation,
                'last_error' => $shipment->last_error,
            ])->values(),
        ];
    }

    /** Название вида, как в списке «Тип отправления». За границу — по коду страны в отправленном запросе. */
    private function typeName(?string $mailType, ?string $mailCategory, ?PochtaShipment $shipment): string
    {
        $russia = (int) config('pochta_countries.RU', 643);
        $direct = (int) data_get($shipment?->request, 'mail-direct', $russia);

        return app(PochtaDeliveryService::class)->shipmentTypeName($mailType, $mailCategory, $direct !== $russia);
    }

    /** @return array{current_page: int, last_page: int, per_page: int, total: int} */
    private function meta($paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    /** Ответ с файлом (PDF или архив), который открывается во вкладке или скачивается. */
    private function file(array $file): Response
    {
        return response($file['body'], 200, [
            'Content-Type' => $file['content_type'],
            'Content-Disposition' => 'inline; filename="'.$file['filename'].'"',
        ]);
    }

    /** Исключения отправлений превращаются в ответ с понятным текстом; остальное попадает в лог. */
    private function guard(callable $callback): JsonResponse|Response
    {
        try {
            return $callback();
        } catch (PochtaShipmentException $exception) {
            return $this->error($exception->getMessage(), $exception->status, $exception->errors ? ['errors' => $exception->errors] : []);
        } catch (Throwable $exception) {
            report($exception);

            return $this->error('Не удалось выполнить действие с Почтой России. Подробности в журнале сервера.', 500);
        }
    }

    private function ok(string $message, array $data = [], int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, ...$data], $status);
    }

    private function error(string $message, int $status = 400, array $extra = []): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message, ...$extra], $status);
    }
}
