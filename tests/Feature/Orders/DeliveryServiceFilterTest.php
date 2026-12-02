<?php

namespace Tests\Feature\Orders;

use App\Models\DeliveryMethod;
use App\Models\Order;
use App\Models\User;
use App\Services\Order\OrderFilterService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Фильтр «Доставка» в списке заказов: способы без службы доставки (курьер, e-mail, «не требуется»)
 * находятся, а код способа не относится к двум службам сразу.
 */
class DeliveryServiceFilterTest extends TestCase
{
    use DatabaseTransactions;

    private function method(string $code): DeliveryMethod
    {
        return DeliveryMethod::query()->where('code', $code)->first()
            ?? DeliveryMethod::create(['name' => 'method-'.$code, 'code' => $code, 'is_active' => true]);
    }

    private function matched(array $services, array $scopeIds): array
    {
        return app(OrderFilterService::class)
            ->applyFilters(Order::query()->whereIn('id', $scopeIds), Request::create('/orders', 'GET', ['delivery_service' => $services]))
            ->pluck('id')->sort()->values()->all();
    }

    public function test_methods_without_a_delivery_company_can_be_filtered(): void
    {
        $courier = Order::factory()->create(['delivery_method_id' => $this->method('courier')->id]);
        $email = Order::factory()->create(['delivery_method_id' => $this->method('email')->id]);
        $none = Order::factory()->create(['delivery_method_id' => $this->method('none')->id]);
        $cdek = Order::factory()->create(['delivery_method_id' => $this->method('cdek_pickup')->id]);
        $scope = [$courier->id, $email->id, $none->id, $cdek->id];

        $this->assertSame([$courier->id], $this->matched(['courier'], $scope));
        $this->assertSame([$email->id], $this->matched(['email'], $scope));
        $this->assertSame([$none->id], $this->matched(['none'], $scope));
        $this->assertSame(
            collect([$courier->id, $email->id])->sort()->values()->all(),
            $this->matched(['courier', 'email'], $scope),
        );
    }

    public function test_filter_api_returns_every_service_with_its_codes(): void
    {
        $response = $this->actingAs(User::factory()->create(), 'sanctum')->getJson('/api/delivery/services/filter');

        $response->assertOk();
        $services = collect($response->json())->keyBy('value');

        foreach (['courier' => 'Курьером', 'email' => 'Электронная почта', 'none' => 'Доставка не требуется', 'boxberry_pickup' => 'Пункт самовывоза Boxberry'] as $key => $label) {
            $this->assertSame($label, $services[$key]['label'], $key);
        }
        $this->assertSame(['courier'], $services['courier']['codes']);
        $this->assertContains('russian_post_notification', $services['russian_post_office']['codes']);
    }

    public function test_every_service_code_belongs_to_exactly_one_service(): void
    {
        $seen = [];
        foreach (config('delivery_services') as $key => $service) {
            foreach ($service['codes'] as $code) {
                if (isset($seen[$code])) {
                    $this->fail("Код {$code} входит в две службы: {$seen[$code]} и {$key}");
                }
                $seen[$code] = $key;
            }
        }

        $this->assertNotEmpty($seen);
    }
}
