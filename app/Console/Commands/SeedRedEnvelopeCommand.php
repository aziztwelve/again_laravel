<?php

namespace App\Console\Commands;

use App\Models\PromoCode;
use App\Models\RedEnvelope;
use App\Models\RedEnvelopeGift;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Боевая настройка акции «Красный конверт» 21–24 декабря 2026: четыре общих промокода-сертификата, конверт
 * и четыре подарка с текстами писем из документа «Красный конверт: письма». Повторный запуск ничего не
 * перезаписывает (менеджер мог поправить тексты); `--force` обновляет всё по документу.
 *
 * Запуск: php artisan red-envelope:seed [--dry-run] [--inactive] [--force]
 */
class SeedRedEnvelopeCommand extends Command
{
    protected $signature = 'red-envelope:seed {--dry-run : только показать, что будет создано} {--inactive : создать конверт выключенным} {--force : обновить уже существующие записи}';

    protected $description = 'Создать промокоды и конверт акции «Красный конверт» (21–24.12.2026)';

    private const ENVELOPE_NAME = 'Красный конверт 2026';

    /** Русские буквы выглядят как латинские (К, Е, Н, О, Р, С, Т, Х): алфавит кода проверяется явно. */
    private const CYRILLIC = 'cyrillic';

    private const LATIN = 'latin';

    public function handle(): int
    {
        $definitions = $this->definitions();

        foreach ($definitions as $definition) {
            $pattern = $definition['script'] === self::CYRILLIC ? '/^[\p{Cyrillic}0-9]+$/u' : '/^[A-Za-z0-9]+$/';
            if (! preg_match($pattern, $definition['code'])) {
                $this->error("Код «{$definition['code']}» содержит буквы не того алфавита ({$definition['script']}).");

                return self::FAILURE;
            }
        }

        $this->info('Конверт: '.self::ENVELOPE_NAME.', с 21.12.2026 00:00 по 24.12.2026 23:59:59 (МСК), порог 4 500 ₽');
        foreach ($definitions as $definition) {
            $this->line(sprintf('  %-12s %5d ₽  вес %d', $definition['code'], $definition['amount'], $definition['weight']));
        }

        if ($this->option('dry-run')) {
            $this->warn('Пробный запуск: в базу ничего не записано.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($definitions) {
            $envelope = RedEnvelope::withTrashed()->where('name', self::ENVELOPE_NAME)->first();
            if (! $envelope) {
                $envelope = new RedEnvelope();
            } elseif (! $this->option('force')) {
                $this->warn('Конверт уже есть: тексты и настройки не перезаписываются (используйте --force).');
            }

            if (! $envelope->exists || $this->option('force')) {
                $envelope->fill($this->envelopeAttributes());
                $envelope->save();
                if ($envelope->trashed()) {
                    $envelope->restore();
                }
            }

            foreach ($definitions as $definition) {
                $promo = $this->promoCode($definition);
                $gift = RedEnvelopeGift::query()
                    ->where('red_envelope_id', $envelope->id)
                    ->where('promo_code_id', $promo->id)
                    ->first();

                if ($gift && ! $this->option('force')) {
                    $this->line("  подарок {$definition['code']} уже есть");

                    continue;
                }

                ($gift ?? new RedEnvelopeGift())->fill([
                    'red_envelope_id' => $envelope->id,
                    'promo_code_id' => $promo->id,
                    'weight' => $definition['weight'],
                    'email_subject' => $definition['subject'],
                    'email_preheader' => $definition['preheader'],
                    'email_intro' => $definition['intro'],
                    'email_body' => $definition['body'],
                    'email_signoff' => $definition['signoff'],
                    'email_image' => 'red-envelope/certificate-'.$definition['amount'].'.jpg',
                ])->save();
                $this->info("  подарок {$definition['code']} готов");
            }
        });

        $this->info('Готово. Проверьте конверт и промокоды в админке до 21 декабря.');

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function envelopeAttributes(): array
    {
        return [
            'name' => self::ENVELOPE_NAME,
            'description' => 'К каждому оплаченному заказу от 4 500 ₽ (товары после скидок, без доставки) на сайте с 21 по 24 декабря 2026 — сертификат на следующую покупку: 500, 1 000, 1 500 или 3 000 ₽.',
            'starts_at' => Carbon::create(2026, 12, 21, 0, 0, 0, 'Europe/Moscow'),
            'ends_at' => Carbon::create(2026, 12, 24, 23, 59, 59, 'Europe/Moscow'),
            'paid_grace_minutes' => 60,
            'is_active' => ! $this->option('inactive'),
            'min_order_amount' => 4500,
            'email_link_url' => 'https://again8.ru/go/ws8dk83t',
            'email_button_label' => 'Выбрать бельё',
            'email_prize_text' => '25 декабря среди всех заказов акции разыграем два приза по 30 000 ₽. Твой заказ уже участвует, делать ничего не нужно.',
            'email_footnote' => 'Промокод действует один раз и не складывается с другими промокодами. Не знаешь свой размер – напиши нам в любой мессенджер на сайте, поможем подобрать. Полные правила акции – на again8.ru.',
        ];
    }

    /** Общий промокод-сертификат: фиксированная скидка, только привязанным клиентам, 1–31 января 2027. */
    private function promoCode(array $definition): PromoCode
    {
        $promo = PromoCode::withTrashed()->where('code', $definition['code'])->first();
        if ($promo && ! $this->option('force')) {
            $this->line("  промокод {$definition['code']} уже есть");

            return $promo;
        }

        $image = $this->copyImage($definition['amount']);
        $promo ??= new PromoCode();
        $promo->fill([
            'code' => $definition['code'],
            'description' => sprintf(
                'Сертификат из красного конверта на %s ₽. На любой заказ от 3 000 ₽, с 1 по 31 января 2027. Действует один раз и не складывается с другими промокодами.',
                number_format($definition['amount'], 0, ',', ' ')
            ),
            'image' => $image,
            'discount_amount' => $definition['amount'],
            'discount_type' => 'fixed',
            'discount_behavior' => PromoCode::DISCOUNT_BEHAVIOR_STACK,
            'starts_at' => Carbon::create(2027, 1, 1, 0, 0, 0, 'Europe/Moscow'),
            'expires_at' => Carbon::create(2027, 1, 31, 23, 59, 59, 'Europe/Moscow'),
            'max_uses' => null,
            'min_order_amount' => 3000,
            'is_active' => true,
            // Не «скрытый»: скрытые коды ЛК не показывает. Привязка клиентов ограничивает применение.
            'customer_type' => PromoCode::CUSTOMER_TYPE_AUTHORIZED,
            'type' => 'all',
            'applies_to_all_products' => true,
            'applies_to_all_clients' => false,
            'template_type' => PromoCode::TEMPLATE_RED_ENVELOPE,
        ]);
        $promo->save();
        if ($promo->trashed()) {
            $promo->restore();
        }
        $this->info("  промокод {$definition['code']} готов");

        return $promo;
    }

    private function copyImage(int $amount): string
    {
        $source = database_path('seeders/assets/red-envelope/certificate-'.$amount.'.jpg');
        $target = 'promo_codes/red-envelope-'.$amount.'.jpg';
        if (is_file($source)) {
            Storage::disk('public')->put($target, file_get_contents($source));
        }

        return $target;
    }

    /** @return array<int, array<string, mixed>> */
    private function definitions(): array
    {
        return [
            [
                'code' => 'КРАСНЫЙ500', 'script' => self::CYRILLIC, 'amount' => 500, 'weight' => 70,
                'subject' => 'Твой красный конверт открыт: внутри 500 ₽',
                'preheader' => 'Промокод заработает 1 января',
                'intro' => '{name}, спасибо за заказ! К нему полагался красный конверт, и вот что внутри: 500 ₽ на следующую покупку.',
                'body' => "Код написан русскими буквами, проще его скопировать.\nМожно спокойно дождаться посылки, примерить бельё и в январе добавить ещё одну пару, под другие дни цикла.",
                'signoff' => 'С наступающим! Команда AGAIN',
            ],
            [
                'code' => 'КОНВЕРТ1000', 'script' => self::CYRILLIC, 'amount' => 1000, 'weight' => 20,
                'subject' => '1 000 ₽ из красного конверта – твои',
                'preheader' => 'Потратить можно в январе',
                'intro' => '{name}, спасибо за заказ! Открываем твой красный конверт: внутри 1 000 ₽ на следующую покупку.',
                'body' => "Код написан русскими буквами, проще его скопировать.\nЕсли не знаешь, с чего начать, посмотри Comfort. Он бесшовный, под светлыми брюками и платьем его не видно.",
                'signoff' => 'Пусть праздники пройдут спокойно. Команда AGAIN',
            ],
            [
                'code' => 'RED1500', 'script' => self::LATIN, 'amount' => 1500, 'weight' => 8,
                'subject' => 'В твоём конверте 1 500 ₽',
                'preheader' => 'Такой выпадает редко',
                'intro' => '{name}, спасибо за заказ! Тебе повезло больше, чем многим: в красном конверте 1 500 ₽. Такой сертификат выпадает в 8% случаев.',
                'body' => 'В январе на него можно собрать свой менструальный гардероб: например, тонкий Strong, который подходит и на день, и на ночь, и бесшовный Comfort под светлую одежду.',
                'signoff' => 'С наступающим! Команда AGAIN',
            ],
            [
                'code' => 'KONVERT3000', 'script' => self::LATIN, 'amount' => 3000, 'weight' => 2,
                'subject' => '3 000 ₽! Тебе достался самый редкий конверт',
                'preheader' => 'Такой выпадает в 2% случаев',
                'intro' => '{name}, спасибо за заказ! А теперь сюрприз: в твоём красном конверте 3 000 ₽. Это самый крупный сертификат, он выпадает в 2% случаев.',
                'body' => "Он действует на любой заказ от 3 000 ₽. Если соберёшь чуть дороже, доплатишь только разницу и доставку.\nПромокод лучше никому не пересылать: он твой.",
                'signoff' => 'Радуемся вместе с тобой. Команда AGAIN',
            ],
        ];
    }
}
