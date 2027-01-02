<?php

namespace Tests\Feature;

use App\Models\CdekOrder;
use App\Models\Order;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PublicOrderCdekTrackingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_public_order_page_shows_cdek_number_and_tracking_link(): void
    {
        $order = Order::factory()->create(['view_token' => bin2hex(random_bytes(16)), 'tracking_number' => null, 'moysklad_order_uuid' => null]);
        CdekOrder::create([
            'order_id' => $order->id, 'external_order_number' => 'order-'.$order->id, 'delivery_type' => 'pickup', 'tariff_code' => 136,
            'creation_state' => 'SUCCESSFUL', 'cdek_number' => '10347281436', 'status_code' => 'ACCEPTED_AT_PICK_UP_POINT',
            'tracking_url' => 'https://www.cdek.ru/ru/tracking?order_id=10347281436',
        ]);

        $response = $this->getJson('/api/public/orders/'.$order->view_token)->assertOk();

        $response->assertJsonPath('order.tracking_number', '10347281436');
        $response->assertJsonPath('order.delivery_tracking.tracking_url', 'https://www.cdek.ru/ru/tracking?order_id=10347281436');
    }

    public function test_order_page_and_admin_card_show_the_term_chosen_at_checkout(): void
    {
        $method = \App\Models\DeliveryMethod::firstOrCreate(['code' => 'cdek_pickup'], ['name' => 'cdek-pickup-test', 'is_active' => true]);
        $order = Order::factory()->create([
            'view_token' => bin2hex(random_bytes(16)), 'moysklad_order_uuid' => null, 'delivery_method_id' => $method->id,
            // Дата, которую сервер ставит сам, на срок не влияет.
            'delivery_date' => '2027-01-04 00:00:00', 'delivery_data' => ['provider' => 'cdek', 'delivery_type' => 'pickup', 'period' => ['min' => 6, 'max' => 7]],
        ]);

        $this->getJson('/api/public/orders/'.$order->view_token)->assertOk()->assertJsonPath('order.delivery_term.days', '6–7 дней');
        \Laravel\Sanctum\Sanctum::actingAs(\App\Models\User::factory()->create());
        $this->getJson("/api/orders/{$order->id}/view")->assertOk()->assertJsonPath('delivery_term.days', '6–7 дней');
    }
}
