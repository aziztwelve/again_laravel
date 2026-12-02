<?php

namespace Tests\Feature\Discounts;

use App\Http\Requests\DiscountRequest;
use App\Models\Discount;
use App\Models\PromoCode;
use App\Models\Promotion;
use App\Services\PromoCode\PromoCodeValidationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * Дата окончания промокода, акции и скидки действует включительно: если окончание 20.09, то и 20.09 они работают
 * до конца дня (форма админки присылает дату как «2026-09-20T00:00:00.000Z»).
 */
class InclusiveEndDateTest extends TestCase
{
    use DatabaseTransactions;

    private const FORM_END = '2026-09-20T00:00:00.000Z';

    private function promoCode(mixed $expiresAt): PromoCode
    {
        return PromoCode::create([
            'code' => 'END'.strtoupper(uniqid()),
            'discount_amount' => 10,
            'discount_type' => 'percentage',
            'starts_at' => '2026-09-01T00:00:00.000Z',
            'expires_at' => $expiresAt,
            'is_active' => true,
            'customer_type' => PromoCode::CUSTOMER_TYPE_ALL,
            'applies_to_all_clients' => true,
            'applies_to_all_products' => true,
            'discount_behavior' => PromoCode::DISCOUNT_BEHAVIOR_REPLACE,
        ])->refresh();
    }

    private function raw(string $table, int $id, string $column, ?string $value): void
    {
        DB::table($table)->where('id', $id)->update([$column => $value]);
    }

    public function test_promo_code_end_date_without_time_is_stored_as_end_of_day(): void
    {
        $promo = $this->promoCode(self::FORM_END);

        $this->assertSame('2026-09-20 23:59:59', $promo->expires_at->format('Y-m-d H:i:s'));
    }

    public function test_promo_code_works_on_the_end_date_and_not_after(): void
    {
        $promo = $this->promoCode(self::FORM_END);

        $this->travelTo(now()->setDate(2026, 9, 19)->setTime(23, 0));
        $this->assertTrue($promo->isValid());

        $this->travelTo(now()->setDate(2026, 9, 20)->setTime(0, 5));
        $this->assertTrue($promo->isValid());
        $this->assertTrue(app(PromoCodeValidationService::class)->validate($promo->code)['success']);

        $this->travelTo(now()->setDate(2026, 9, 20)->setTime(23, 30));
        $this->assertTrue($promo->isValid());
        $this->assertTrue(app(PromoCodeValidationService::class)->validate($promo->code)['success']);

        $this->travelTo(now()->setDate(2026, 9, 21)->setTime(0, 1));
        $this->assertFalse($promo->isValid());
        $expired = app(PromoCodeValidationService::class)->validate($promo->code);
        $this->assertFalse($expired['success']);
        $this->assertSame('PROMO_EXPIRED', $expired['code']);
    }

    public function test_promotion_works_on_the_end_date_and_not_after(): void
    {
        $promotion = Promotion::create([
            'name' => 'Акция '.uniqid(),
            'starts_at' => '2026-09-01T00:00:00.000Z',
            'ends_at' => self::FORM_END,
            'min_purchase_amount' => 0,
            'allow_promo_codes' => false,
            'is_stackable' => false,
            'is_active' => true,
            'priority' => 0,
        ])->refresh();

        $this->assertSame('2026-09-20 23:59:59', $promotion->ends_at->format('Y-m-d H:i:s'));

        $this->travelTo(now()->setDate(2026, 9, 20)->setTime(12, 0));
        $this->assertTrue($promotion->isActive());

        $this->travelTo(now()->setDate(2026, 9, 21)->setTime(0, 1));
        $this->assertFalse($promotion->isActive());
    }

    public function test_discount_works_on_the_end_date_and_not_after(): void
    {
        $discount = Discount::create([
            'name' => 'Скидка '.uniqid(),
            'type' => 'percentage',
            'value' => 10,
            'is_active' => true,
            'customer_type' => 'all',
            'discount_type' => 'specific',
            'starts_at' => '2026-09-01T00:00:00.000Z',
            'ends_at' => self::FORM_END,
        ])->refresh();

        $this->assertSame('2026-09-20 23:59:59', $discount->ends_at->format('Y-m-d H:i:s'));

        $this->travelTo(now()->setDate(2026, 9, 20)->setTime(18, 0));
        $this->assertTrue($discount->isValid());

        $this->travelTo(now()->setDate(2026, 9, 21)->setTime(0, 1));
        $this->assertFalse($discount->isValid());
    }

    public function test_end_date_with_a_time_and_null_are_kept_as_they_are(): void
    {
        $this->assertSame('2026-09-20 17:30:00', $this->promoCode('2026-09-20 17:30:00')->expires_at->format('Y-m-d H:i:s'));

        $unlimited = $this->promoCode(null);
        $this->assertNull($unlimited->expires_at);
    }

    public function test_saving_an_already_normalized_date_again_does_not_change_it(): void
    {
        $promo = $this->promoCode(self::FORM_END);

        // Админка при сохранении присылает ту же дату ещё раз.
        $promo->update(['expires_at' => self::FORM_END]);
        $this->assertSame('2026-09-20 23:59:59', $promo->refresh()->expires_at->format('Y-m-d H:i:s'));

        $promo->update(['expires_at' => '2026-09-20 23:59:59']);
        $this->assertSame('2026-09-20 23:59:59', $promo->refresh()->expires_at->format('Y-m-d H:i:s'));
    }

    public function test_dates_are_sent_to_the_admin_without_a_time_zone(): void
    {
        // Админка читает дату как календарный день. Если отдать момент в UTC («...T20:59:59Z»), то в браузере
        // с поясом UTC+5 это уже следующий день, и при сохранении формы дата уезжает вперёд.
        $promo = $this->promoCode(self::FORM_END);
        $this->assertSame('2026-09-20T23:59:59', $promo->toArray()['expires_at']);
        $this->assertSame('2026-09-01T00:00:00', $promo->toArray()['starts_at']);
        $this->assertSame('2026-09-20T23:59:59', json_decode($promo->toJson(), true)['expires_at']);

        $promotion = Promotion::create([
            'name' => 'Акция '.uniqid(), 'starts_at' => '2026-09-01T00:00:00.000Z', 'ends_at' => self::FORM_END,
            'min_purchase_amount' => 0, 'allow_promo_codes' => false, 'is_stackable' => false, 'is_active' => true, 'priority' => 0,
        ])->refresh();
        $this->assertSame('2026-09-20T23:59:59', $promotion->toArray()['ends_at']);
        $this->assertSame('2026-09-01T00:00:00', $promotion->toArray()['starts_at']);

        $discount = Discount::create([
            'name' => 'Скидка '.uniqid(), 'type' => 'percentage', 'value' => 10, 'is_active' => true,
            'customer_type' => 'all', 'discount_type' => 'specific', 'starts_at' => '2026-09-01T00:00:00.000Z', 'ends_at' => self::FORM_END,
        ])->refresh();
        $resource = json_decode((new \App\Http\Resources\DiscountResource($discount))->toJson(), true);
        $this->assertSame('2026-09-20T23:59:59', $resource['ends_at']);
        $this->assertSame('2026-09-01T00:00:00', $resource['starts_at']);
        $this->assertSame('20.09.2026', $resource['ends_at_formatted']);
    }

    public function test_unlimited_and_unselected_dates_do_not_break_serialization(): void
    {
        $this->assertNull($this->promoCode(null)->toArray()['expires_at']);

        // Запрос выбрал только часть колонок: отсутствующее поле не должно появиться в JSON.
        $promo = $this->promoCode(self::FORM_END);
        $partial = PromoCode::query()->select('id', 'code')->find($promo->id)->toArray();
        $this->assertArrayNotHasKey('expires_at', $partial);
        $this->assertSame($promo->code, $partial['code']);
    }

    public function test_discount_may_start_and_end_on_the_same_day(): void
    {
        $rules = (new DiscountRequest())->rules();

        $validator = Validator::make(
            ['starts_at' => '2026-09-20', 'ends_at' => '2026-09-20', 'is_unlimited' => false],
            ['starts_at' => $rules['starts_at'], 'ends_at' => $rules['ends_at']],
        );

        $this->assertFalse($validator->errors()->has('ends_at'), json_encode($validator->errors()->all()));

        $earlier = Validator::make(
            ['starts_at' => '2026-09-20', 'ends_at' => '2026-09-19'],
            ['starts_at' => $rules['starts_at'], 'ends_at' => $rules['ends_at']],
        );
        $this->assertTrue($earlier->errors()->has('ends_at'));
    }

    public function test_migration_moves_old_midnight_end_dates_to_end_of_day_only(): void
    {
        $midnight = $this->promoCode(self::FORM_END);
        $this->raw('promo_codes', $midnight->id, 'expires_at', '2031-05-10 00:00:00');
        $withTime = $this->promoCode('2031-05-10 17:00:00');
        $this->raw('promo_codes', $withTime->id, 'expires_at', '2031-05-10 17:00:00');
        $unlimited = $this->promoCode(null);

        (require base_path('database/migrations/2026_12_03_120000_make_end_dates_inclusive.php'))->up();

        $this->assertSame('2031-05-10 23:59:59', $midnight->refresh()->expires_at->format('Y-m-d H:i:s'));
        $this->assertSame('2031-05-10 17:00:00', $withTime->refresh()->expires_at->format('Y-m-d H:i:s'));
        $this->assertNull($unlimited->refresh()->expires_at);
    }
}
