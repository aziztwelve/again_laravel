<?php

namespace Tests\Feature\PromoCode;

use App\Models\Client;
use App\Models\PromoCode;
use App\Services\PromoCode\PromoCodeValidationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Промокод на день рождения с аудиторией «Скрыт» (так настроен Promo_BIRTHDAY) клиент видит в своём профиле:
 * письмо ведёт именно туда. Остальные скрытые промокоды (личные, UGC, разовые) по-прежнему не показываются.
 */
class BirthdayPromoProfileTest extends TestCase
{
    use DatabaseTransactions;

    private function client(): Client
    {
        return Client::create(['email' => 'bday-'.uniqid().'@example.com', 'password' => bcrypt('secret')]);
    }

    private function hiddenPromo(array $attributes = []): PromoCode
    {
        return PromoCode::create(array_merge([
            'code' => 'BDAY'.strtoupper(uniqid()),
            'discount_amount' => 500,
            'discount_type' => 'fixed',
            'is_active' => true,
            'type' => 'all',
            'customer_type' => PromoCode::CUSTOMER_TYPE_HIDDEN,
            'applies_to_all_clients' => false,
            'applies_to_all_products' => true,
            'template_type' => 'birthday',
        ], $attributes));
    }

    private function link(PromoCode $promo, Client $client, bool $birthday): void
    {
        DB::table('promo_code_client')->insert([
            'promo_code_id' => $promo->id,
            'client_id' => $client->id,
            'birthday_discount' => $birthday,
            'notified_at' => $birthday ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function listed(Client $client): array
    {
        Sanctum::actingAs($client);

        return collect($this->getJson('/api/promo-code-clients/available-promo-codes?client_id='.$client->id)->assertOk()->json('data'))
            ->pluck('code')->all();
    }

    public function test_hidden_birthday_promo_is_listed_for_the_client_it_was_issued_to(): void
    {
        $client = $this->client();
        $promo = $this->hiddenPromo();
        $this->link($promo, $client, true);

        $this->assertContains($promo->code, $this->listed($client));
        $this->assertTrue(app(PromoCodeValidationService::class)->validate($promo->code, $client)['success']);
    }

    public function test_it_is_not_listed_for_other_clients(): void
    {
        $owner = $this->client();
        $stranger = $this->client();
        $promo = $this->hiddenPromo();
        $this->link($promo, $owner, true);

        $this->assertNotContains($promo->code, $this->listed($stranger));
    }

    public function test_hidden_promo_linked_without_the_birthday_flag_stays_hidden(): void
    {
        $client = $this->client();
        $promo = $this->hiddenPromo(['template_type' => 'regular']);
        $this->link($promo, $client, false);

        $this->assertNotContains($promo->code, $this->listed($client));
    }

    public function test_listed_birthday_promo_carries_the_notification_date_for_the_card(): void
    {
        $client = $this->client();
        $promo = $this->hiddenPromo();
        $this->link($promo, $client, true);

        Sanctum::actingAs($client);
        $row = collect($this->getJson('/api/promo-code-clients/available-promo-codes?client_id='.$client->id)->assertOk()->json('data'))
            ->firstWhere('code', $promo->code);

        // Карточка «Мои акции» считает срок как дата письма + 6 дней.
        $this->assertNotEmpty($row['notified_at']);
        $this->assertEquals(1, $row['birthday_discount']);
    }

    public function test_inactive_birthday_promo_is_not_listed(): void
    {
        $client = $this->client();
        $promo = $this->hiddenPromo(['is_active' => false]);
        $this->link($promo, $client, true);

        $this->assertNotContains($promo->code, $this->listed($client));
    }
}
