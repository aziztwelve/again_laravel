<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\TrafficChannel;
use App\Http\Controllers\Controller;
use App\Services\Traffic\TrafficSourcesReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Раздел «Аналитика → Источники посещений». */
class TrafficSourcesController extends Controller
{
    private const MAX_DAYS = 1100;

    public function __construct(private readonly TrafficSourcesReport $report) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
            'previous_from' => 'nullable|required_with:previous_to|date_format:Y-m-d',
            'previous_to' => 'nullable|required_with:previous_from|date_format:Y-m-d',
            'channels' => 'nullable|array',
            'channels.*' => [Rule::enum(TrafficChannel::class)],
        ]);

        [$from, $to] = $this->period($data);
        if (! empty($data['previous_from'])) {
            [$prevFrom, $prevTo] = $this->range($data['previous_from'], $data['previous_to'], 'previous_from');
        } else {
            // Сравниваем с таким же по длине периодом перед выбранным.
            $prevTo = $from->subDay();
            $prevFrom = $prevTo->subDays((int) $from->diffInDays($to));
        }

        return response()->json($this->report->build($from, $to, $prevFrom, $prevTo, $data['channels'] ?? []));
    }

    public function details(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
            'channel' => ['required', Rule::enum(TrafficChannel::class)],
            'subchannel' => 'nullable|string|max:100',
        ]);
        [$from, $to] = $this->period($data);

        return response()->json(['data' => $this->report->details($from, $to, $data['channel'], $data['subchannel'] ?? null)]);
    }

    /** По умолчанию — последние 30 дней, как в InSales. */
    private function period(array $data): array
    {
        $to = $data['to'] ?? now()->toDateString();

        return $this->range($data['from'] ?? CarbonImmutable::parse($to)->subDays(29)->toDateString(), $to, 'from');
    }

    private function range(string $from, string $to, string $field): array
    {
        $from = CarbonImmutable::parse($from)->startOfDay();
        $to = CarbonImmutable::parse($to)->startOfDay();
        if ($from > $to) {
            throw ValidationException::withMessages([$field => 'Начало периода позже его конца.']);
        }
        if ($from->diffInDays($to) > self::MAX_DAYS) {
            throw ValidationException::withMessages([$field => 'Период слишком длинный: выберите не больше трёх лет.']);
        }

        return [$from, $to];
    }
}
