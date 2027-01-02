<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Дополнительный контакт клиента. Основные лежат в clients.email и user_profiles. */
class ClientContact extends Model
{
    public const PHONE = 'phone';

    public const EMAIL = 'email';

    public const TELEGRAM = 'telegram';

    public const VK = 'vk';

    public const MAX = 'max';

    /** Где лежит основной id мессенджера. */
    public const MESSENGER_COLUMNS = [
        self::TELEGRAM => 'telegram_user_id',
        self::VK => 'vk_user_id',
        self::MAX => 'max_user_id',
    ];

    protected $fillable = ['client_id', 'type', 'value', 'normalized', 'is_primary'];

    protected $casts = ['is_primary' => 'boolean'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** Единый вид для сравнения: 8/7/+7 у телефона, регистр у email. Пустая строка — контакта нет. */
    public static function normalize(string $type, ?string $value): string
    {
        $value = trim((string) $value);

        if ($type === self::EMAIL) {
            return mb_strtolower($value);
        }

        if ($type === self::PHONE) {
            $digits = preg_replace('/\D+/', '', $value);
            if (strlen($digits) === 10) {
                $digits = '7'.$digits;
            } elseif (strlen($digits) === 11 && $digits[0] === '8') {
                $digits = '7'.substr($digits, 1);
            }

            // В старых профилях вместо пустого телефона встречается «0».
            return strlen($digits) >= 7 ? $digits : '';
        }

        return $value;
    }
}
