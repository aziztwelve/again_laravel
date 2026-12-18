<?php

namespace Tests\Feature\RedEnvelope;

use App\Models\Client;
use App\Models\PromoCode;
use App\Models\RedEnvelope;
use App\Models\RedEnvelopeGift;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Админский API «Красного конверта» и команда боевой настройки. */
class RedEnvelopeAdminAndSeedTest extends TestCase
{
    use DatabaseTransactions;

    private function promo(): PromoCode
    {
        return PromoCode::create([
            'code' => 'ADM'.strtoupper(uniqid()), 'discount_amount' => 500, 'discount_type' => 'fixed',
            'discount_behavior' => 'stack', 'is_active' => true, 'type' => 'all', 'applies_to_all_clients' => false,
            'applies_to_all_products' => true, 'customer_type' => 'authorized',
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Конверт API',
            'starts_at' => '2026-12-21T00:00:00.000Z',
            'ends_at' => '2026-12-24T00:00:00.000Z',
            'is_active' => true,
            'min_order_amount' => 4500,
            'gifts' => [
                ['promo_code_id' => $this->promo()->id, 'weight' => 70, 'drop_limit' => null, 'email_subject' => 'Тема'],
                ['promo_code_id' => $this->promo()->id, 'weight' => 30, 'drop_limit' => 5],
            ],
        ], $overrides);
    }

    public function test_a_customer_token_cannot_reach_the_admin_endpoints(): void
    {
        $envelope = RedEnvelope::create(['name' => 'Чужой', 'min_order_amount' => 100]);
        Sanctum::actingAs(Client::create(['email' => 'c'.uniqid().'@example.com']));

        $this->getJson('/api/red-envelopes')->assertForbidden();
        $this->postJson('/api/red-envelopes', $this->payload())->assertForbidden();
        $this->getJson('/api/red-envelopes/'.$envelope->id)->assertForbidden();
        $this->putJson('/api/red-envelopes/'.$envelope->id, $this->payload())->assertForbidden();
        $this->deleteJson('/api/red-envelopes/'.$envelope->id)->assertForbidden();
        $this->postJson('/api/red-envelopes/'.$envelope->id.'/toggle-active')->assertForbidden();
        $this->getJson('/api/red-envelopes/'.$envelope->id.'/issues')->assertForbidden();
    }

    public function test_staff_creates_lists_updates_and_toggles_an_envelope(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $created = $this->postJson('/api/red-envelopes', $this->payload())->assertCreated();
        $id = $created->json('data.id');
        // Дата без времени действует включительно.
        $this->assertSame('2026-12-24T23:59:59', $created->json('data.ends_at'));
        $this->assertCount(2, $created->json('data.gifts'));
        $this->assertSame(70.0, (float) $created->json('data.gifts.0.share_percent'));

        $this->getJson('/api/red-envelopes')->assertOk()->assertJsonPath('data.0.gifts_count', 2);

        $this->putJson('/api/red-envelopes/'.$id, $this->payload(['name' => 'Новое имя', 'gifts' => [
            ['promo_code_id' => RedEnvelopeGift::where('red_envelope_id', $id)->first()->promo_code_id, 'weight' => 10],
        ]]))->assertOk()->assertJsonPath('data.name', 'Новое имя');
        $this->assertSame(1, RedEnvelopeGift::where('red_envelope_id', $id)->count());

        $this->postJson('/api/red-envelopes/'.$id.'/toggle-active')->assertOk()->assertJsonPath('data.is_active', false);
        $this->getJson('/api/red-envelopes/'.$id.'/issues')->assertOk()->assertJsonPath('data', []);

        $this->deleteJson('/api/red-envelopes/'.$id)->assertOk();
        $this->getJson('/api/red-envelopes/'.$id)->assertNotFound();
    }

    public function test_the_form_validation_rules(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $tooMany = collect(range(1, 11))->map(fn () => ['promo_code_id' => $this->promo()->id, 'weight' => 1])->all();
        $this->postJson('/api/red-envelopes', $this->payload(['gifts' => $tooMany]))->assertStatus(422)->assertJsonValidationErrors('gifts');

        $promo = $this->promo();
        $this->postJson('/api/red-envelopes', $this->payload(['gifts' => [
            ['promo_code_id' => $promo->id, 'weight' => 1], ['promo_code_id' => $promo->id, 'weight' => 2],
        ]]))->assertStatus(422)->assertJsonValidationErrors('gifts.0.promo_code_id');

        $this->postJson('/api/red-envelopes', $this->payload(['ends_at' => '2026-12-20T00:00:00.000Z']))
            ->assertStatus(422)->assertJsonValidationErrors('ends_at');
        $this->postJson('/api/red-envelopes', $this->payload(['min_order_amount' => 0]))
            ->assertStatus(422)->assertJsonValidationErrors('min_order_amount');
        $this->postJson('/api/red-envelopes', $this->payload(['gifts' => [['promo_code_id' => $this->promo()->id, 'weight' => 0]]]))
            ->assertStatus(422)->assertJsonValidationErrors('gifts.0.weight');
    }

    public function test_the_seed_command_creates_four_shared_certificates_and_is_idempotent(): void
    {
        Storage::fake('public');

        $this->artisan('red-envelope:seed', ['--inactive' => true])->assertSuccessful();
        $this->artisan('red-envelope:seed', ['--inactive' => true])->assertSuccessful();

        $envelope = RedEnvelope::where('name', 'Красный конверт 2026')->firstOrFail();
        $this->assertSame(1, RedEnvelope::where('name', 'Красный конверт 2026')->count());
        $this->assertFalse($envelope->is_active);
        $this->assertSame('2026-12-21 00:00:00', $envelope->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-24 23:59:59', $envelope->ends_at->format('Y-m-d H:i:s'));
        $this->assertSame(4500.0, (float) $envelope->min_order_amount);
        $this->assertCount(4, $envelope->gifts);
        $this->assertSame([70, 20, 8, 2], $envelope->gifts->pluck('weight')->all());

        foreach (['КРАСНЫЙ500' => 500, 'КОНВЕРТ1000' => 1000, 'RED1500' => 1500, 'KONVERT3000' => 3000] as $code => $amount) {
            $promo = PromoCode::where('code', $code)->firstOrFail();
            $this->assertSame(1, PromoCode::where('code', $code)->count());
            $this->assertSame((float) $amount, (float) $promo->discount_amount);
            $this->assertSame('fixed', $promo->discount_type);
            $this->assertSame(3000.0, (float) $promo->min_order_amount);
            $this->assertFalse($promo->applies_to_all_clients);
            $this->assertSame(PromoCode::TEMPLATE_RED_ENVELOPE, $promo->template_type);
            $this->assertSame('2027-01-01 00:00:00', $promo->starts_at->format('Y-m-d H:i:s'));
            $this->assertSame('2027-01-31 23:59:59', $promo->expires_at->format('Y-m-d H:i:s'));
            Storage::disk('public')->assertExists('promo_codes/red-envelope-'.$amount.'.jpg');
        }
    }

    public function test_the_seed_command_does_not_overwrite_edited_texts_without_force(): void
    {
        Storage::fake('public');
        $this->artisan('red-envelope:seed', ['--inactive' => true])->assertSuccessful();
        $envelope = RedEnvelope::where('name', 'Красный конверт 2026')->firstOrFail();
        $envelope->update(['email_button_label' => 'Моя кнопка']);
        $envelope->gifts->first()->update(['email_subject' => 'Моя тема']);

        $this->artisan('red-envelope:seed', ['--inactive' => true])->assertSuccessful();
        $this->assertSame('Моя кнопка', $envelope->fresh()->email_button_label);
        $this->assertSame('Моя тема', $envelope->gifts()->first()->email_subject);

        $this->artisan('red-envelope:seed', ['--inactive' => true, '--force' => true])->assertSuccessful();
        $this->assertSame('Выбрать бельё', $envelope->fresh()->email_button_label);
    }
    public function test_the_preview_command_renders_a_letter_without_touching_the_database(): void
    {
        Storage::fake('public');
        $this->artisan('red-envelope:seed', ['--inactive' => true])->assertSuccessful();
        $path = sys_get_temp_dir().'/red-envelope-preview-'.uniqid().'.html';
        $links = \DB::table('promo_code_client')->count();
        $issues = \DB::table('red_envelope_issues')->count();

        $this->artisan('red-envelope:preview', ['code' => 'RED1500', '--name' => 'Анна', '--html' => $path])
            ->expectsOutputToContain('Тема: В твоём конверте 1 500 ₽')
            ->assertSuccessful();

        $html = file_get_contents($path);
        @unlink($path);
        $this->assertStringContainsString('Анна, спасибо за заказ!', $html);
        $this->assertStringContainsString('RED1500', $html);
        $this->assertStringContainsString('С 1 по 31 января, на любой заказ от 3 000 ₽', $html);
        $this->assertStringContainsString('Такой сертификат выпадает в 8% случаев.', $html);
        $this->assertStringNotContainsString('войди в личный кабинет', $html);
        $this->assertSame($links, \DB::table('promo_code_client')->count());
        $this->assertSame($issues, \DB::table('red_envelope_issues')->count());

        $this->artisan('red-envelope:preview', ['code' => 'НЕТТАКОГО'])->assertFailed();
    }
}
